<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity E5: Einlass auf die Chat-Adresse (gchat-gate.php, gchat-einlass.php, gchat.php, inc/modules/gchat_tor.php) mit echten
 * Anmeldungen. Nur Testkonten; kein Netz außer 127.0.0.1 (eingebauter PHP-Server, beide Adressen über den Host-Kopf).
 *   php tools/tests/gchat_tor_test.php      (SQLite)      php tools/ci/my.php tools/tests/gchat_tor_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngct-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('SV_SUPERUSERS_FILE', $tmp . '/superuser');
$cfg = $GLOBALS['__db_cfg'] ?? null;
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/gchat_tor.php';
require_once $root . '/inc/modules/me.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db(); $nc = nx_db(); $tag = bin2hex(random_bytes(3));
set_setting('site_url', 'http://site.test');

$mkRole = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $mkRole('GctUse', ['community.use']); $rNone = $mkRole('GctNone', []); $rAdm = $mkRole('GctAdm', ['community.use', 'admin.access']);
$U = []; $V = [];
foreach (['ann' => $rUse, 'bob' => $rUse, 'nob' => $rNone, 'adm' => $rAdm] as $k => $r) {
    $U[$k] = auth_create('gct' . $k . $tag, 'Test-Passwort-123!', $r, 'GCT ' . $k);
    $V[$k] = 'usr_' . str_repeat(substr(md5($k), 0, 1), 8) . '-1111-2222-3333-' . substr(md5($k . $tag), 0, 12);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, '', ?)")->execute([$U[$k], $V[$k], 'GCT ' . $k, time()]);
    nx_account_ensure($V[$k], 'GCT ' . $k, 'Test');
}

$free = function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s); return $p; };
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
file_put_contents($tmp . '/router.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export($tmp . '/superuser', true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; $root = ' . var_export(realpath($root), true) . '; chdir($root);'
    . ' $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $_SERVER["SCRIPT_NAME"] = $p;'
    . ' if (strpos($p, "/__") === 0) { require $root . "/inc/core/pages.php"; require_once $root . "/inc/core/security.php"; auth_session();'
    . '   if ($p === "/__login") { auth_finish_login(user_load((int)$_GET["u"]), false, "", explode(",", $_GET["f"] ?? "password")); if (!empty($_GET["no2fa"])) $_SESSION["auth"]["no2fa"] = true; }'
    . '   if ($p === "/__logout") auth_logout(); if ($p === "/__preview") $_SESSION["auth"]["preview"] = (int)$_GET["r"]; echo "ok"; exit; }'
    . ' if (!in_array($p, ["/gchat.php", "/gchat-gate.php", "/gchat-einlass.php", "/gchatapi.php", "/datenschutz.php", "/me.php"], true)) { http_response_code(404); exit; } require $root . $p;');
$PORT = $free();
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $PORT, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null,
    getenv() + ['PHP_CLI_SERVER_WORKERS' => '4', 'GN_GCHAT_HOST' => 'dm.test']);
putenv('GN_GCHAT_HOST=dm.test');
for ($i = 0; $i < 80 && !@fsockopen('127.0.0.1', $PORT); $i++) usleep(100000);

/** Ein Browser: je Host ein eigener Cookie-Topf → [Status, Köpfe (klein, Set-Cookie als Liste), Inhalt] */
function req(array &$jar, string $host, string $path, array $o = []): array {
    global $PORT;
    $head = []; $set = [];
    $h = ['Host: ' . $host];
    if (!empty($jar[$host])) $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($jar[$host]), $jar[$host]));
    foreach ($o['h'] ?? [] as $k => $v) $h[] = "$k: $v";
    $ch = curl_init('http://127.0.0.1:' . $PORT . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$head, &$set) { $p = explode(':', $l, 2); if (count($p) === 2) { $k = strtolower(trim($p[0])); if ($k === 'set-cookie') $set[] = trim($p[1]); else $head[$k] = trim($p[1]); } return strlen($l); }]
        + (isset($o['post']) ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $o['post']] : []));
    $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    foreach ($set as $c) {
        [$pair] = explode(';', $c, 2); [$k, $v] = explode('=', $pair, 2);
        if (stripos($c, 'Max-Age=0') !== false || $v === 'deleted') unset($jar[$host][$k]); else $jar[$host][$k] = $v;
    }
    return [$code, $head + ['set-cookie' => $set], $body];
}
/** Ziel der Startseite (Verweis, dem ihr Skript folgt) als Pfad + Abfrage */
function go(array $r): string { return preg_match('/id="gch-go" href="([^"]+)"/', $r[2], $m) ? (string)preg_replace('#^https?://[^/]+#', '', html_entity_decode($m[1])) : ''; }
/** Pfad + Abfrage einer Weiterleitung */
function loc(array $r): string { $u = (string)($r[1]['location'] ?? ''); return (string)preg_replace('#^https?://[^/]+#', '', $u); }
function login(array &$jar, int $uid, string $factors = 'password', bool $no2fa = false): void { req($jar, 'site.test', '/__login?u=' . $uid . '&f=' . $factors . ($no2fa ? '&no2fa=1' : '')); }
/** Chat öffnen wie ein Browser: gchat → gate → einlass. → ['gate' => …, 'einlass' => …, 'ticket' => Pfad] */
function enter(array &$jar, bool $redeem = true): array {
    ch_db()->exec("DELETE FROM chat_wait_rate WHERE k LIKE 'gcc600|%'");   // Einlass-Bremse: eigene Prüfung unten
    $a = req($jar, 'dm.test', '/gchat.php');
    if (str_contains($a[2], 'id="gch-ask"')) $a = req($jar, 'dm.test', '/gchat.php?weiter=1');   // schon einmal angemeldet gewesen: Klick
    $g = req($jar, 'site.test', go($a), ['h' => ['Sec-Fetch-Site' => 'same-site']]);
    $out = ['start' => $a, 'gate' => $g, 'ticket' => loc($g)];
    if ($redeem && str_starts_with(loc($g), '/gchat-einlass.php')) $out['einlass'] = req($jar, 'dm.test', loc($g));
    return $out;
}
function csrf(array &$jar): string { $r = req($jar, 'dm.test', '/gchat.php'); return preg_match('/name="csrf-token" content="([^"]+)"/', $r[2], $m) ? $m[1] : ''; }
function api(array &$jar, string $a, string $token, array $body = [], array $head = []): array {
    $r = req($jar, 'dm.test', '/gchatapi.php?a=' . $a, ['post' => json_encode((object)$body), 'h' => $head + ['Content-Type' => 'application/json', 'Origin' => 'http://dm.test', 'X-CSRF-Token' => $token]]);
    return (json_decode($r[2], true) ?: []) + ['_code' => $r[0]];
}
$q = function (string $sql, array $p = []) use ($db) { $st = $db->prepare($sql); $st->execute($p); $v = $st->fetchColumn(); $st->closeCursor(); return $v; };
$exec = function (string $sql, array $p = []) use ($db) { $db->prepare($sql)->execute($p); };

try {
    $ann = []; login($ann, $U['ann']);
    // ---------- Schalter aus, Adressen ----------
    $r = req($ann, 'site.test', '/gchat.php'); t($r[0] === 404, 'gchat.php auf der Hauptadresse → 404');
    $r = req($ann, 'site.test', '/gchat-einlass.php?t=x'); t($r[0] === 404, 'Einlass auf der Hauptadresse → 404');
    $r = req($ann, 'dm.test', '/gchat.php'); t($r[0] === 503 && !str_contains($r[2], '<script'), 'Schalter Standard aus → 503');
    $r = req($ann, 'site.test', '/gchat-gate.php?b=' . str_repeat('a', 43)); t($r[0] === 404, 'Schalter aus → kein Ticket');
    set_setting(GCC_SETTING, '1');

    // ---------- Kopfzeilen, Weiterleitungen ----------
    $r = req($ann, 'dm.test', '/gchat.php');
    $csp = (string)($r[1]['content-security-policy'] ?? '');
    t($r[0] === 200 && !isset($r[1]['location']) && preg_match('#^/gchat-gate\.php\?b=[A-Za-z0-9_-]{43}$#D', go($r)) === 1 && str_contains($r[2], 'href="http://site.test/gchat-gate.php?b=')
        && str_contains($r[2], 'assets/js/gchat-start.js') && substr_count($r[2], '<script') === 1, 'ohne Sitzung → Startseite ohne HTTP-Weiterleitung (der Teil hinter # bleibt hier)');
    t(str_starts_with((string)($r[1]['set-cookie'][0] ?? ''), GCT_BIND_COOKIE . '=') && str_contains($r[1]['set-cookie'][0], 'Secure; HttpOnly; SameSite=Lax') && !str_contains($r[1]['set-cookie'][0], 'Domain'), 'Bindungs-Cookie __Host-');
    foreach (["default-src 'none'", "script-src 'self'", "worker-src 'self'", "require-trusted-types-for 'script'", 'trusted-types gn-scrypt', "frame-ancestors 'none'", "form-action 'none'", "base-uri 'none'", "object-src 'none'"] as $d)
        t(str_contains($csp, $d), 'Richtlinie: ' . $d);
    t(!str_contains($csp, 'unsafe') && !isset($r[1]['content-security-policy-report-only']), 'keine unsafe-Freigaben, keine zweite Vorschlags-Richtlinie');
    t(($r[1]['referrer-policy'] ?? '') === 'no-referrer' && ($r[1]['cross-origin-opener-policy'] ?? '') === 'same-origin' && ($r[1]['cross-origin-resource-policy'] ?? '') === 'same-origin'
        && ($r[1]['x-frame-options'] ?? '') === 'DENY' && str_contains((string)($r[1]['permissions-policy'] ?? ''), 'camera=()') && str_contains((string)($r[1]['cache-control'] ?? ''), 'no-store'), 'no-referrer, COOP/CORP, kein Rahmen, knappe Berechtigungen, no-store');
    $r = req($ann, 'dm.test', '/gchat.php?selftest=' . str_repeat('ab', 16));
    t($r[0] === 200 && $r[2] === gct_selftest_answer(str_repeat('ab', 16)), 'Selbsttest-Antwort');
    $anon = []; $r = enter($anon);
    t($r['gate'][0] === 302 && str_starts_with((string)$r['gate'][1]['location'], 'admin.php?next=gchat-gate.php'), 'nicht angemeldet → Anmeldung der Webseite');
    $r = req($ann, 'site.test', '/gchat-gate.php'); t($r[0] === 303 && ($r[1]['location'] ?? '') === 'http://dm.test/gchat.php', 'ohne Bindung → erst zur Chat-Adresse');
    $x = req($ann, 'dm.test', '/gchat.php');
    $r = req($ann, 'site.test', go($x), ['h' => ['Sec-Fetch-Site' => 'cross-site']]);
    t($r[0] === 200 && str_contains($r[2], 'method="post" action="gchat-gate.php"') && str_contains($r[2], 'name="_csrf"'), 'fremde Seite → nur Bestätigung, kein Ticket');
    $r = req($ann, 'site.test', '/gchat-gate.php', ['post' => http_build_query(['b' => str_repeat('a', 43)]), 'h' => ['Origin' => 'https://boese.example']]);
    t($r[0] === 403, 'Bestätigung von fremder Herkunft → 403');

    // ---------- Ticket: einmalig, anderer Browser, abgelaufen ----------
    $e = enter($ann, false);
    t($e['gate'][0] === 303 && preg_match('#^/gchat-einlass\.php\?t=[A-Za-z0-9_-]{43}$#', $e['ticket']) === 1, 'angemeldet → Einlass-Ticket');
    $bobby = []; login($bobby, $U['bob']); req($bobby, 'dm.test', '/gchat.php');
    $r = req($bobby, 'dm.test', $e['ticket']); t($r[0] === 403 && !isset($bobby['dm.test'][GCC_COOKIE]), 'anderer Browser (fremdes Konto) → kein Zugang');
    $none = []; $r = req($none, 'dm.test', $e['ticket']); t($r[0] === 403, 'ohne Bindungs-Cookie → kein Zugang');
    t((int)$q('SELECT COUNT(*) FROM gct_tickets') === 1, 'fremde Versuche verbrennen das Ticket nicht');
    $keep = $ann;
    $r = req($ann, 'dm.test', $e['ticket']);
    t($r[0] === 303 && ($r[1]['location'] ?? '') === 'gchat.php?neu=1' && isset($ann['dm.test'][GCC_COOKIE]) && !isset($ann['dm.test'][GCT_BIND_COOKIE]), 'richtiger Browser → eigene Sitzung, Bindung gelöscht');
    t(str_contains(implode('|', $r[1]['set-cookie']), 'Secure; HttpOnly; SameSite=Lax'), 'Sitzungs-Cookie: Secure, HttpOnly, SameSite');
    $r = req($keep, 'dm.test', $e['ticket']); t($r[0] === 403, 'Ticket nur einmal');
    t($q('SELECT id FROM gct_sessions') === hash('sha256', $ann['dm.test'][GCC_COOKIE]), 'in der Datenbank nur die Prüfsumme');
    $old = []; login($old, $U['bob']); $e = enter($old, false); $exec('UPDATE gct_tickets SET expires = ?', [time() - 1]);
    $r = req($old, 'dm.test', $e['ticket']); t($r[0] === 403 && !isset($old['dm.test'][GCC_COOKIE]), 'abgelaufenes Ticket → kein Zugang');

    // ---------- Seite und Schnittstelle ----------
    $r = req($ann, 'dm.test', '/gchat.php');
    t($r[0] === 200 && str_contains($r[2], 'Chat wird vorbereitet') && str_contains($r[2], 'assets/js/gc-e2ecore.js?v=') && !preg_match('/<script(?![^>]*\ssrc=)|\sstyle=|\son[a-z]+=/i', $r[2]), 'Gerüst ohne Inline-Skripte/-Stile');
    $tok = csrf($ann);
    $r = api($ann, 'state', $tok); t($r['_code'] === 200 && ($r['me'] ?? '') === $V['ann'], 'Schnittstelle: angemeldet über die eigene Sitzung');
    $r = api($ann, 'room_list', $tok, ['e2e' => 1]); t($r['_code'] === 200 && isset($r['servers']) && ($r['me'] ?? '') !== '', 'room_list lesend');
    $r = api($ann, 'room_send', $tok, ['room' => 1, 'text' => 'x']); t($r['_code'] === 400, 'andere room_-Aktionen gibt es hier nicht');
    t(api($ann, 'state', 'falsch')['_code'] === 403, 'falsches CSRF-Token → 403');
    $bob = []; login($bob, $U['bob']); enter($bob); $tokB = csrf($bob);
    t($tokB !== '' && $tokB !== $tok && api($bob, 'state', $tok)['_code'] === 403 && api($bob, 'state', $tokB)['me'] === $V['bob'], 'fremdes Konto: Token gilt nur für die eigene Sitzung');
    // Sicherung nahe 2 MB durch die ganze Strecke: eigene Sitzung, CSRF, gchatapi.php, Datenbank und zurück
    $bd = bin2hex(random_bytes(8)); $bin = 'GCB1' . chr(17) . chr(8) . chr(1) . chr(2) . chr(0) . random_bytes(16) . hex2bin($bd) . pack('J', time());
    $blk = base64_encode($bin . random_bytes(GCC_BACKUP_MAX - strlen($bin) - 100));
    $r = api($ann, 'backup_put', $tok, ['device' => $bd, 'base' => 0, 'data' => $blk]);
    t(($r['ver'] ?? 0) === 1 && strlen($blk) > 2700000 && GCC_BODY_MAX['backup_put'] >= 3 * 1048576, 'Sicherung nahe 2 MB (' . strlen($blk) . ' Zeichen) wird nicht bei 1 MB abgeschnitten ' . json_encode($r));
    $back = api($ann, 'backup_get', $tok, ['device' => $bd]);
    t(($back['data'] ?? '') === $blk, '… und kommt Byte für Byte zurück');
    api($ann, 'backup_del', $tok, ['device' => $bd]);
    $forged = ['dm.test' => [GCC_COOKIE => dr_b64u(random_bytes(32))]];
    t(api($forged, 'state', $tok)['_code'] === 401, 'erfundenes Cookie → 401');
    $main = []; login($main, $U['ann']); $r = req($main, 'dm.test', '/gchat.php'); t($r[0] === 200 && go($r) !== '' && !str_contains($r[2], 'csrf-token'), 'Cookie der Hauptseite zählt auf der Chat-Adresse nicht');
    $r = req($ann, 'site.test', '/gchat.php?neu=1'); $loop = []; $r = req($loop, 'dm.test', '/gchat.php?neu=1'); t($r[0] === 403, 'ohne Sitzung direkt nach dem Einlass → Hinweis statt Schleife');

    // ---------- Abmelden, Passwortwechsel, eigene Abmeldung ----------
    req($ann, 'site.test', '/__logout');
    t(api($ann, 'state', $tok)['_code'] === 401 && (int)$q('SELECT COUNT(*) FROM gct_sessions WHERE user_id = ?', [$U['ann']]) === 0, 'Abmelden auf der Webseite beendet hier');
    login($ann, $U['ann']); enter($ann); $tok = csrf($ann); t(api($ann, 'state', $tok)['_code'] === 200, 'neu eingelassen');
    user_bump_sessions($U['ann']); t(api($ann, 'state', $tok)['_code'] === 401, 'Passwortwechsel / überall abmelden beendet hier');
    login($ann, $U['ann']); enter($ann); $tok = csrf($ann);
    $r = api($ann, 'logout', $tok); t($r['_code'] === 200 && ($ann['dm.test'][GCC_COOKIE] ?? '') === 'out' && api($ann, 'state', $tok)['_code'] === 401, 'logout: nur die Sitzung hier');
    $r = req($ann, 'dm.test', '/gchat.php');
    t($r[0] === 200 && go($r) === '' && str_contains($r[2], 'id="gch-ask" href="gchat.php?weiter=1"') && !str_contains($r[2], 'gchat-gate.php'), 'nach Abmelden/Ablauf: nie von selbst zur Hauptseite, nur auf Klick');
    $r = req($ann, 'dm.test', '/gchat.php?weiter=1'); t(go($r) !== '' && (int)$q('SELECT COUNT(*) FROM user_sessions WHERE user_id = ?', [$U['ann']]) === 1, 'die Webseite bleibt angemeldet');

    // ---------- Konto: deaktiviert, Bann, Recht, Community-Sperre ----------
    enter($ann); $tok = csrf($ann);
    $exec('UPDATE users SET active = 0 WHERE id = ?', [$U['ann']]); t(api($ann, 'state', $tok)['_code'] === 401, 'deaktiviert → 401');
    $exec('UPDATE users SET active = 1 WHERE id = ?', [$U['ann']]); login($ann, $U['ann']); enter($ann); $tok = csrf($ann);
    require_once $root . '/inc/modules/bans.php';
    $boss = auth_create('gctboss' . $tag, 'Test-Passwort-123!', 1, 'Chefin');
    ban_create(user_load($boss), ['who' => 'gctann' . $tag, 'reason' => 'Testbann für den Einlass']);
    t(api($ann, 'state', $tok)['_code'] === 401, 'Bann → 401');
    $ban = []; login($ban, $U['ann']); $e = enter($ban, false); t(!str_starts_with($e['ticket'], '/gchat-einlass.php'), 'gebannt → kein Ticket');
    $exec('DELETE FROM user_sessions WHERE user_id = ?', [$U['ann']]);
    $db->exec('DELETE FROM bans'); $db->exec('DELETE FROM ban_links'); $exec('UPDATE users SET active = 1 WHERE id = ?', [$U['ann']]);
    $nob = []; login($nob, $U['nob']); $e = enter($nob, false); t($e['gate'][0] === 403, 'ohne Recht community.use → 403');
    login($ann, $U['ann']); $e = enter($ann); $tok = csrf($ann);
    $exec('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?', [$rUse, 'community.use']);
    $r = req($ann, 'dm.test', '/gchat.php'); t($r[0] === 403 && api($ann, 'state', $tok)['_code'] === 403, 'Recht entzogen: Seite und Schnittstelle 403');
    $exec('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)', [$rUse, 'community.use']);
    $nc->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$V['ann']]);
    t(api($ann, 'state', $tok)['code'] === 'locked', 'Community-Sperre → 403 locked');
    $nc->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$V['ann']]);

    // ---------- Wartung, Lockdown, Vorschau ----------
    set_setting('maintenance', '1');
    $r = api($ann, 'state', $tok); t($r['_code'] === 503 && $r['code'] === 'maintenance', 'Wartung → 503');
    t(req($ann, 'dm.test', '/gchat.php')[0] === 403, 'Wartung: Seite zu');
    $w = []; login($w, $U['bob']); t(enter($w, false)['gate'][0] === 403, 'Wartung: kein Ticket');
    t(api($ann, 'backup_del', $tok, ['all' => 1])['_code'] === 200, 'eigene Sicherung löschen geht auch in der Wartung');
    set_setting('maintenance', '0'); t(api($ann, 'state', $tok)['_code'] === 200, 'nach der Wartung läuft die Sitzung weiter');
    set_setting('gn_lockdown', '1');
    t(api($ann, 'state', $tok)['_code'] === 401, 'Lockdown → Sitzung endet');
    $w = []; login($w, $U['bob']); t(enter($w, false)['gate'][0] === 403, 'Lockdown: kein Ticket');
    set_setting('gn_lockdown', '0');
    $pv = []; login($pv, $U['adm'], 'password,totp'); req($pv, 'site.test', '/__preview?r=' . $rUse);
    t(!str_starts_with(enter($pv, false)['ticket'], '/gchat-einlass.php'), '„Ansicht als Rolle“: kein Einlass');

    // ---------- zweiter Faktor ohne PHP-Sitzung, fresh, Leerlauf ----------
    $exec('UPDATE users SET totp_secret = ? WHERE id = ?', ['JBSWY3DPEHPK3PXP', $U['adm']]);
    $a1 = []; login($a1, $U['adm'], 'password', true); t(!str_starts_with(enter($a1, false)['ticket'], '/gchat-einlass.php'), 'Admin ohne bewiesenen zweiten Faktor → kein Ticket');
    $a2 = []; login($a2, $U['adm'], 'password,totp'); $before = time(); enter($a2); $tokA = csrf($a2);
    t(api($a2, 'state', $tokA)['_code'] === 200, 'Admin mit 2FA: die Schnittstelle verlangt keine PHP-Sitzung');
    t((int)$q('SELECT proved FROM gct_sessions WHERE user_id = ?', [$U['adm']]) === 1 && abs((int)$q('SELECT fresh FROM gct_sessions WHERE user_id = ?', [$U['adm']]) - $before) <= 5, 'fresh = Zeit der letzten Anmeldung');
    $idle = twofa_pk_idle() * 60;
    $exec('UPDATE gct_sessions SET active = ?, seen = ? WHERE user_id = ?', [time() - $idle + 120, time() - 60, $U['adm']]);
    api($a2, 'state', $tokA);
    t((int)$q('SELECT active FROM gct_sessions WHERE user_id = ?', [$U['adm']]) < time() - $idle + 200, 'Hintergrund-Abfragen zählen nicht als Tätigkeit');
    api($a2, 'state', $tokA, [], ['X-GN-Active' => '1']);
    t((int)$q('SELECT active FROM gct_sessions WHERE user_id = ?', [$U['adm']]) >= time() - 5, 'gemeldete Tätigkeit zählt');
    $exec('UPDATE gct_sessions SET active = ?, seen = ? WHERE user_id = ?', [time() - $idle - 60, time(), $U['adm']]);
    t(api($a2, 'state', $tokA)['_code'] === 401, 'Sperre nach Leerlauf → neu über die Hauptseite');
    login($ann, $U['ann']); enter($ann); $tok = csrf($ann);
    $exec('UPDATE gct_sessions SET seen = ? WHERE user_id = ?', [time() - GCT_IDLE - 5, $U['ann']]);
    t(api($ann, 'state', $tok)['_code'] === 401, 'lange ohne Abruf → Sitzung weg');
    enter($ann); $tok = csrf($ann); $exec('UPDATE gct_sessions SET created = ? WHERE user_id = ?', [time() - GCT_MAX - 5, $U['ann']]);
    t(api($ann, 'state', $tok)['_code'] === 401, 'Höchstdauer');
    enter($ann); $exec('UPDATE gct_sessions SET seen = ? WHERE user_id = ?', [time() - GCT_IDLE - 5, $U['ann']]);
    set_setting('gchat_schema', '1');   // (Einstellungen dieses Prozesses sind zwischengespeichert)
    t(gct_cleanup() >= 1 && (int)$q('SELECT COUNT(*) FROM gct_sessions WHERE user_id = ?', [$U['ann']]) === 0, 'Aufräumen');

    // ---------- Freigabeliste ----------
    $f = gct_files();
    t($f['php'] === ['gchat.php', 'gchat-einlass.php', 'gchatapi.php'], 'nur diese drei Skripte');
    t(array_search('assets/js/gchat-start.js', $f['js'], true) === 0 && array_search('assets/js/gchat-proto.js', $f['js'], true) < array_search('assets/js/gchat-store.js', $f['js'], true), 'Ladereihenfolge der Skripte');
    $lines = array_filter(preg_split('/\R/', file_get_contents($root . '/inc/data/gchat-files.txt')), fn($l) => $l !== '' && $l[0] !== '#');
    t(count($lines) === array_sum(array_map('count', $f)), 'jede Zeile der Liste wird verstanden');
    foreach (array_merge($f['css'], $f['img']) as $p) if (!is_file($root . '/' . $p)) { t(false, 'Datei der Liste fehlt: ' . $p); }

    // ---------- Kopplungs-Code (#k=…) über die Anmeldung ----------
    if (trim((string)shell_exec('command -v node 2>/dev/null')) !== '') {
        $js = <<<'JS'
const src = require('fs').readFileSync(process.argv[2], 'utf8');
const data = new Map(), store = { setItem: (k, v) => data.set(k, v), getItem: k => data.has(k) ? data.get(k) : null, removeItem: k => data.delete(k) };
let out = [], now = 1000;
function page(url, start) {
    const u = new URL(url), seen = { replaced: null, hash: u.hash };
    const location = { get hash() { return seen.hash; }, pathname: u.pathname, search: u.search, replace: x => { seen.replaced = x; } };
    const history = { replaceState: (a, b, to) => { seen.hash = new URL(to, u).hash; seen.url = to; } };
    new Function('window', 'document', 'location', 'history', 'Date', src)({ sessionStorage: store }, { getElementById: id => id === (start === 'ask' ? 'gch-ask' : start ? 'gch-go' : '') ? { href: 'https://site.test/gchat-gate.php?b=x' } : null }, location, history, { now: () => now });
    return seen;
}
const a = page('https://dm.test/gchat.php#k=ABCDEFGH234567', true);
out.push(a.replaced === 'https://site.test/gchat-gate.php?b=x' && a.hash === '' && data.size === 1);
const b = page('https://dm.test/gchat.php?neu=1', false);
out.push(b.hash === '#k=ABCDEFGH234567' && data.size === 0);
page('https://dm.test/gchat.php#k=ABC', true); now += 180001;
out.push(page('https://dm.test/gchat.php', false).hash === '' && data.size === 0);
page('https://dm.test/gchat.php#<img>', true);
out.push(data.size === 0 && page('https://dm.test/gchat.php', false).hash === '');
const c = page('https://dm.test/gchat.php#k=KLICK', 'ask');
out.push(c.replaced === null && c.hash === '' && data.size === 1);
const d = page('https://dm.test/gchat.php?weiter=1', true), e = page('https://dm.test/gchat.php?weiter=1', false);
out.push(d.replaced !== null && e.hash === '#k=KLICK' && e.url === '/gchat.php#k=KLICK');
console.log(out.join(','));
JS;
        file_put_contents($tmp . '/frag.js', $js);
        $res = trim((string)shell_exec('node ' . escapeshellarg($tmp . '/frag.js') . ' ' . escapeshellarg($root . '/assets/js/gchat-start.js') . ' 2>&1'));
        t($res === 'true,true,true,true,true,true', 'Start-Skript: Code gemerkt, nie weitergegeben, nach 3 Minuten weg, nur Code-Form; nach 401 erst auf Klick, „?weiter=1“ verschwindet: ' . $res);
    }

    // ---------- Selbsttest und Schalter ----------
    set_setting(GCC_SETTING, '0'); set_setting('site_url', 'https://site.test');
    $good = function (string $url) {
        $path = parse_url($url, PHP_URL_PATH); parse_str((string)parse_url($url, PHP_URL_QUERY), $qs);
        if (isset($qs['selftest'])) return ['code' => 200, 'headers' => ['content-security-policy' => GCT_CSP, 'referrer-policy' => 'no-referrer'], 'body' => gct_selftest_answer($qs['selftest'])];
        if ($path === '/gchatapi.php') return ['code' => 405, 'headers' => [], 'body' => ''];
        if (str_ends_with($path, '.js')) return ['code' => 200, 'headers' => ['content-type' => 'text/javascript'], 'body' => ''];
        return ['code' => 404, 'headers' => [], 'body' => ''];
    };
    $me = user_load($boss);
    $dns = ['site.test' => ['192.0.2.10'], 'dm.test' => ['192.0.2.10']];
    $GLOBALS['__gct_resolve'] = function (string $h) use (&$dns) { return $dns[$h] ?? []; };
    $GLOBALS['__gct_fetch'] = fn(string $u) => ['code' => 0, 'headers' => [], 'body' => ''];
    $err = ''; try { gct_switch($me, true); } catch (InvalidArgumentException $ex) { $err = $ex->getMessage(); }
    t($err !== '' && !gcc_enabled(), 'nicht erreichbar → bleibt aus');
    $GLOBALS['__gct_fetch'] = function (string $u) use ($good) { $r = $good($u); if (parse_url($u, PHP_URL_PATH) === '/index.php') $r['code'] = 200; return $r; };
    $err = ''; try { gct_switch($me, true); } catch (InvalidArgumentException $ex) { $err = $ex->getMessage(); }
    t(str_contains($err, '404') && !gcc_enabled(), 'fremde Seiten erreichbar → bleibt aus');
    $GLOBALS['__gct_fetch'] = $good;
    $err = ''; try { gct_switch(['preview' => ['role' => 1]] + $me, true); } catch (InvalidArgumentException $ex) { $err = $ex->getMessage(); }
    t($err !== '' && !gcc_enabled(), '„Ansicht als Rolle“ schaltet nicht');
    $dns['dm.test'] = ['198.51.100.7'];
    $err = ''; try { gct_switch($me, true); } catch (InvalidArgumentException $ex) { $err = $ex->getMessage(); }
    t(str_contains($err, '198.51.100.7') && str_contains($err, 'gehört nicht zu diesem Server') && !gcc_enabled(), 'DNS zeigt woanders hin → gemeldet, bleibt aus');
    $dns['dm.test'] = [];
    $err = ''; try { gct_switch($me, true); } catch (InvalidArgumentException $ex) { $err = $ex->getMessage(); }
    t(str_contains($err, 'DNS-Eintrag fehlt') && !gcc_enabled(), 'ohne DNS-Eintrag → gemeldet');
    $dns['dm.test'] = ['192.0.2.10'];
    t(str_contains(gct_switch($me, true), 'dm.test → 192.0.2.10') && gcc_enabled(), 'Selbsttest gut → an, nennt die Adresse');
    gct_switch($me, false); t(!gcc_enabled(), 'aus geht immer');
    $menu = function (): array { require_once dirname(__DIR__, 2) . '/inc/modules/community.php'; foreach (gc_menu()['austausch'][2] as $e) if ($e[0] === 'chat') return $e; return []; };
    t($menu()[4] === 'soon', 'Menü: aus → nur Platzhalter');
    set_setting(GCC_SETTING, '1'); t($menu()[3] === 'https://dm.test/gchat.php' && $menu()[4] === 'reuse', 'Menü: an → Verweis auf die Chat-Adresse');

    // ---------- Einlass-Bremse ----------
    set_setting(GCC_SETTING, '1'); set_setting('site_url', 'http://site.test');
    $br = []; login($br, $U['bob']); $codes = [];
    ch_db()->exec("DELETE FROM chat_wait_rate WHERE k LIKE 'gcc600|%'");
    while (time() % 600 > 540) sleep(1);
    for ($i = 0; $i <= GCT_TICKETS_PER_10MIN; $i++) { $x = req($br, 'site.test', '/gchat-gate.php?b=' . str_repeat('a', 43), ['h' => ['Sec-Fetch-Site' => 'same-site']]); $codes[] = $x[0]; }
    t(array_count_values($codes) === [303 => 20, 429 => 1], 'höchstens 20 Tickets je Konto in 10 Minuten ' . json_encode(array_count_values($codes)));
    set_setting(GCC_SETTING, '0');

    // ---------- Datenschutz und Export ----------
    set_setting('site_url', 'http://site.test');
    set_setting(GCC_SETTING, '1'); $anon = []; $on = req($anon, 'site.test', '/datenschutz.php');
    t($on[0] === 200 && str_contains($on[2], 'id="browser-chat"') && str_contains($on[2], 'höchstens ' . CH_WEB_DEVICES . ' Browser'), 'Datenschutz: eingeschaltet → Abschnitt mit Fristen aus dem Code');
    set_setting(GCC_SETTING, '0'); $off = req($anon, 'site.test', '/datenschutz.php');
    t($off[0] === 200 && !str_contains($off[2], 'browser-chat') && !str_contains($off[2], 'dm.test'), 'Datenschutz: aus → nichts davon');
    $cdb = ch_db(); $dev = bin2hex(random_bytes(8));
    $cdb->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_pub, spk_sig, created, last_seen, gn_uid, kind) VALUES (?, ?, 'x', 'y', 'p', 's', ?, ?, ?, 'web')")->execute([$dev, $V['ann'], time(), time(), $U['ann']]);
    $cdb->prepare('INSERT INTO gcc_backup (device_id, vrc_id, user_id, ver, data, created, updated) VALUES (?, ?, ?, 1, ?, ?, ?)')->execute([$dev, $V['ann'], $U['ann'], 'R0NCMQ==', time(), time()]);
    $cdb->prepare("INSERT INTO chat_dev_gone (device_id, vrc_id, at, kind) VALUES ('0000000000000000', ?, ?, 'web')")->execute([$V['ann'], time()]);
    $cdb->prepare("INSERT INTO gcc_pair (pid, vrc_id, app_device, state, m1, m2, m3, m4, m5, created, expires) VALUES (?, ?, ?, 0, '', '', '', '', '', ?, ?)")->execute([bin2hex(random_bytes(16)), $V['ann'], $dev, time(), time() + 60]);
    $cdb->prepare('INSERT INTO chat_blobs (id, owner, allow, size, created) VALUES (?, ?, ?, 7, ?)')->execute([bin2hex(random_bytes(16)), $V['ann'], $V['bob'], time()]);
    $x = me_export(user_load($U['ann']))['browser_chat'] ?? [];
    t(count($x['devices'] ?? []) === 1 && ($x['backups'][0]['data'] ?? '') === 'R0NCMQ==' && count($x['removed_devices'] ?? []) === 1 && count($x['pairings'] ?? []) === 1 && count($x['attachments'] ?? []) === 1, 'Export: Geräte, Sicherung (Chiffretext), Vermerke, Kopplungen, Anhänge');
    t(!str_contains(json_encode($x), $V['bob']), 'Export: keine fremden Kennungen');
    t(!isset(me_export(user_load($U['bob']))['browser_chat']['backups'][0]), 'Export: nur das eigene Konto');
    // ---------- Löschen auf der Hauptseite, unabhängig vom Schalter ----------
    $stored = req($anon, 'site.test', '/datenschutz.php');
    t(!gcc_enabled() && str_contains($stored[2], 'id="browser-chat"') && str_contains($stored[2], 'gerade abgeschaltet') && str_contains($stored[2], 'Kennung der Webseiten-Sitzung') && str_contains($stored[2], 'Blockierliste')
        && str_contains($stored[2], '14 Tage') && str_contains($stored[2], 'Encrypted browser chat'), 'Datenschutz: aus, aber Daten gespeichert → Abschnitt bleibt (mit englischem Satz)');
    $appDev = bin2hex(random_bytes(8));
    $cdb->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_pub, spk_sig, created, last_seen, gn_uid, kind) VALUES (?, ?, 'x', 'y', 'p', 's', ?, ?, ?, '')")->execute([$appDev, $V['ann'], time(), time(), $U['ann']]);
    $mine = []; login($mine, $U['ann']); $page = req($mine, 'site.test', '/me.php?tab=privacy');
    t($page[0] === 200 && str_contains($page[2], 'Chat-Sicherungen und Geräte löschen') && str_contains($page[2], '1 Browser-Gerät(e), 1 verschlüsselte'), 'Knopf da, wenn Daten da sind (auch abgeschaltet)');
    $csrfMain = preg_match('/name="_csrf" value="([^"]+)"/', $page[2], $m) ? $m[1] : '';
    $post = ['tab' => 'privacy', 'action' => 'priv', 'do' => 'gchat_erase', 'confirm' => '1'];
    $left = fn() => [count(array_filter(gcc_web_data($U['ann']))), (int)ch_db()->query("SELECT COUNT(*) FROM chat_devices WHERE device_id = '$appDev'")->fetchColumn()];
    req($mine, 'site.test', '/me.php', ['post' => http_build_query($post), 'h' => ['Origin' => 'http://site.test']]);
    t($left() === [2, 1], 'ohne CSRF-Schlüssel wird nichts gelöscht');
    req($mine, 'site.test', '/me.php', ['post' => http_build_query(['_csrf' => $csrfMain, 'confirm' => '0'] + $post), 'h' => ['Origin' => 'http://site.test']]);
    t($left() === [2, 1], 'ohne Bestätigung wird nichts gelöscht');
    req($mine, 'site.test', '/me.php', ['post' => http_build_query(['_csrf' => $csrfMain] + $post), 'h' => ['Origin' => 'http://site.test']]);
    t($left() === [0, 1], 'gelöscht: Browser-Geräte und Sicherungen; das App-Gerät bleibt');
    $st = $db->prepare("SELECT detail FROM audit_log WHERE user_id = ? AND action = 'Datenschutz' ORDER BY id DESC LIMIT 1"); $st->execute([$U['ann']]); $detail = (string)$st->fetchColumn(); $st->closeCursor();
    t($detail === 'Chat-Sicherungen und Browser-Geräte gelöscht (1 Geräte, 1 Sicherungen)', 'Audit ohne Inhalte: ' . $detail);
    $mail = (int)$q("SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND subject = 'Chat-Daten gelöscht'", [$U['ann']]);
    t($mail === 1, 'Nachricht ins interne Postfach nach dem Löschen (' . $mail . ')');
    t(GCT_COOKIE_AGE === 7 * 86400 && str_contains(gct_cookie_header('x'), 'Max-Age=604800'), 'Merker-Cookie höchstens 7 Tage');
    t(!str_contains(req($mine, 'site.test', '/me.php?tab=privacy')[2], 'Chat-Sicherungen und Geräte löschen'), 'danach kein Knopf mehr');
    $gone = req($anon, 'site.test', '/datenschutz.php'); t(!str_contains($gone[2], 'browser-chat'), 'Datenschutz: aus und nichts gespeichert → Abschnitt weg');

    $log = (string)@file_get_contents($tmp . '/srv.log');
    t(!preg_match('/PHP (Warning|Fatal|Parse|Notice|Deprecated)/', $log), 'Server-Protokoll ohne PHP-Meldungen ' . (preg_match('/PHP .{0,200}/', $log, $m) ? $m[0] : ''));
} catch (Throwable $e) {
    t(false, 'Ausnahme: ' . get_class($e) . ' ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    proc_terminate($proc); proc_close($proc);
    rmrf($tmp);
}
echo "\n$n Tests, $fails Fehler\n";
ob_end_flush();
exit($fails ? 1 : 0);
