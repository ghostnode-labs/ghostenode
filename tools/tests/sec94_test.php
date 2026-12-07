<?php
require_once __DIR__ . '/lib/rootsrc.php';
/**
 * Tests für 9.4 Sicherheit der Webseite – nur Testdaten und Mocks (VRChat über $GLOBALS['__nx_vrc_mock'], DNS/HTTP über
 * $GLOBALS['__net_resolve'] / $GLOBALS['__net_http']), keine echten Konten, kein Netz.
 *   php tools/tests/sec94_test.php              (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/sec94_test.php       (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gns94-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/nexusacct.php';
require $root . '/inc/modules/toybox.php';
require $root . '/inc/core/netguard.php';
require_once __DIR__ . '/_csrf.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rl_reset(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nx = nx_db();
if (db_is_mysql()) foreach (['nexus_accounts', 'nexus_devices', 'nexus_codes', 'nexus_contacts'] as $tb) $nx->exec('DELETE FROM ' . $tb);
$tag = bin2hex(random_bytes(3));
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);
$V = ['ann' => $vid('a'), 'bob' => $vid('b'), 'cat' => $vid('c'), 'eve' => $vid('e')];
// VRChat-Mock: Profile, die das Dienst-Konto sieht, und /auth/user der eigenen Sitzung
$vrc = [];
$saveVrc = function () use (&$vrc, $tmp) { file_put_contents($tmp . '/vrc.json', json_encode($vrc)); };
$GLOBALS['__nx_vrc_mock'] = function (string $who, string $path) use (&$vrc) {
    $k = (strpos($who, 'self:') === 0 ? $who : 'service') . $path;
    if (!isset($vrc[$k])) throw new NxError('VRChat-Profil nicht abrufbar: 404');
    return $vrc[$k];
};

// ---------- Schema / Migration ----------
$cols = db_columns($nx, 'nexus_accounts');
t(in_array('age_src', $cols, true) && in_array('age_old', $cols, true) && in_array('tries', db_columns($nx, 'nexus_codes'), true) && in_array('nexus_contacts', db_tables($nx), true), 'Migration 22: neue Spalten/Tabelle (' . $engine . ')');
$nx->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'Alt', ?, ?, '18+', ?, ?, 1, 0)")->execute([$V['eve'], time(), time(), time(), time() + 86400]);
$e = nx_account($V['eve']);
t(!nx_verified18($e) && !nx_nsfw_allowed($e), 'Freigabe ohne Bestätigung über das Profil (z. B. alte Selbstauskunft) zählt nicht');

// ---------- B: Verknüpfen nur mit Nachweis ----------
t(throws(fn() => nx_register($V['ann'], 'Ann', 'PC'), '/aktualisieren/'), 'alter Weg ohne Nachweis (register) abgeschaltet, deutscher Hinweis');
$c = nx_link_start($V['ann']);
t((bool)preg_match('/^GN-[A-HJ-NP-Z2-9]{6}$/', $c['code']) && $c['expires'] >= time() + 590 && $c['expires'] <= time() + 600, 'link_start: Code „GN-“ + 6 Zeichen, 10 Minuten');
$vrc['service/users/' . $V['ann']] = ['id' => $V['ann'], 'displayName' => 'Ann', 'bio' => 'hallo', 'statusDescription' => '', 'ageVerificationStatus' => 'hidden'];
t(throws(fn() => nx_link_finish($V['ann'], $c['code'], 'PC'), '/steht \(noch\) nicht/'), 'link_finish: Code fehlt im Profil → kein Token');
t(throws(fn() => nx_link_finish($V['ann'], 'GN-AAAAAA', 'PC'), '/passt nicht/'), 'link_finish: falscher Code → kein Token');
$vrc['service/users/' . $V['ann']]['statusDescription'] = 'Nexus ' . $c['code'];
$r = nx_link_finish($V['ann'], strtolower($c['code']), 'PC');
t((bool)preg_match('/^[0-9a-f]{64}$/', $r['token']) && $r['account']['vrc_id'] === $V['ann'] && !$r['account']['verified18'], 'link_finish: Code in der Statusbeschreibung → Token (Groß/klein egal), ohne 18+');
$tokAnn = $r['token'];
t(throws(fn() => nx_link_finish($V['ann'], $c['code'], 'PC'), '/Kein gültiger Code/'), 'Code ist nach Gebrauch verbraucht');
// Übernahme verhindern: schon verknüpfte ID nur mit neuem Nachweis
$c2 = nx_link_start($V['ann']);
$vrc['service/users/' . $V['ann']]['statusDescription'] = '';
t(throws(fn() => nx_link_finish($V['ann'], $c2['code'], 'Angreifer')), 'schon verknüpfte ID: ohne Nachweis kein weiteres Gerät');
for ($i = 0; $i < NX_CODE_TRIES; $i++) { try { nx_link_finish($V['ann'], $c2['code'], 'x'); } catch (Throwable $e) { } }
t(throws(fn() => nx_link_finish($V['ann'], $c2['code'], 'x'), '/Versuche|Kein gültiger/'), 'Code nach zu vielen Versuchen gesperrt');
t((int)$nx->query("SELECT COUNT(*) FROM nexus_devices WHERE vrc_id = " . $nx->quote($V['ann']))->fetchColumn() === 1, 'genau ein Gerät verknüpft');
t(throws(fn() => nx_link_start('usr_kaputt'), '/Ungültige/'), 'ungültige VRChat-ID abgelehnt');

// ---------- C: 18+ nur über das eigene Profil ----------
$acc = nx_auth($tokAnn);
nx_report_age($acc, '18+');
t(!nx_verified18(nx_account($V['ann'])), 'a=age (Selbstauskunft) wird ignoriert');
$mkUser = function (string $k) use ($db, $tag) { $id = auth_create('s94' . $k . $tag, 'Test-Passwort-123!', 2); return $id; };
$roleU = (int)$db->query("SELECT id FROM roles WHERE is_system = 0 ORDER BY id LIMIT 1")->fetchColumn();
$U = [];
foreach (['ann', 'bob', 'adm', 'cat'] as $k) { $U[$k] = auth_create('s94' . $k . $tag, 'Test-Passwort-123!', $roleU ?: 2); }
$db->prepare('UPDATE users SET role_id = 1 WHERE id = ?')->execute([$U['adm']]);
t(throws(fn() => nx_web_verify18($U['ann']), '/VRChat-Konto/'), 'Profil: ohne verbundenes VRChat-Konto keine Bestätigung');
vrc_save_account($U['ann'], ['id' => $V['ann'], 'displayName' => 'Ann'], ['auth' => 'testcookie']);
vrc_save_account($U['bob'], ['id' => $V['bob'], 'displayName' => 'Bob'], ['auth' => 'testcookie']);
$r = nx_web_verify18($U['ann']);
t(!$r['ok'] && !nx_verified18(nx_account($V['ann'])), 'Profil: VRChat meldet keine Verifizierung → keine Freigabe');
$vrc['self:' . $U['ann'] . '/auth/user'] = ['id' => $V['ann'], 'ageVerificationStatus' => '18+', 'ageVerified' => true];
$r = nx_web_verify18($U['ann']);
$a = nx_account($V['ann']);
t($r['ok'] && nx_verified18($a) && $a['age_src'] === 'web' && (int)$a['age_until'] >= time() + 89 * 86400 && (int)$a['age_until'] <= time() + 90 * 86400 + 5, 'Profil: verborgenes Abzeichen, eigene Sitzung meldet 18+ → Verified 18+ für 90 Tage');
$vrc['service/users/' . $V['bob']] = ['id' => $V['bob'], 'displayName' => 'Bob', 'ageVerificationStatus' => '18+'];
set_setting('nexus_age_days', '30');
$r = nx_web_verify18($U['bob']);
t($r['ok'] && (int)nx_account($V['bob'])['age_until'] <= time() + 30 * 86400 + 5, 'Profil: Dienst-Konto sieht „18+“ → bestätigt, Gültigkeit einstellbar (30 Tage)');
set_setting('nexus_age_days', '90');
$vrc['service/users/' . $V['cat']] = ['id' => $V['cat'], 'displayName' => 'Cat', 'ageVerificationStatus' => 'verified'];
vrc_save_account($U['cat'], ['id' => $V['cat'], 'displayName' => 'Cat'], ['auth' => 'x']);
$vrc['self:' . $U['cat'] . '/auth/user'] = ['id' => $V['cat'], 'ageVerificationStatus' => 'hidden', 'ageVerified' => false];
t(!nx_web_verify18($U['cat'])['ok'], 'Profil: nur „18+“ bzw. ageVerified zählt (nicht „verified“/„hidden“)');
$vrc['self:' . $U['cat'] . '/auth/user'] = ['id' => $V['eve'], 'ageVerificationStatus' => '18+', 'ageVerified' => true];
t(!nx_web_verify18($U['cat'])['ok'], 'Profil: Antwort für eine andere VRChat-ID zählt nicht');
// Ablauf und Entziehen
$nx->prepare('UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?')->execute([time() - 5, $V['bob']]);
nx_cron();
t(!nx_verified18(nx_account($V['bob'])) && nx_account($V['bob'])['age_src'] === '', 'abgelaufene Freigabe wird aufgeräumt (neu bestätigen nötig)');
nx_web_verify18($U['bob']);
t(nx_verified18(nx_account($V['bob'])), 'neu bestätigt');
require_once $root . '/inc/admin/nexus_tabs.php';
// Besitzerin 2026-12-05: manuell vergeben darf NUR die Besitzerin (Passwort + 2FA) – Details in tools/tests/age_manual_test.php
t(throws(fn() => admin_nexus_post('nx_age_grant', ['vrc_id' => $V['eve'], 'note' => 'Ausweis geprüft am Montag', 'confirm' => 1, 'days' => 30]), '/Nur die Besitzerin/') && !nx_verified18(nx_account($V['eve'])), 'Admin: manuelle 18+-Freigabe für Nicht-Besitzerinnen unmöglich');
t(throws(fn() => admin_nexus_age_grant(user_load($U['adm']), ['vrc_id' => $V['eve'], 'note' => 'Ausweis geprüft am Montag', 'confirm' => 1, 'days' => 30]), '/Nur die Besitzerin/') && !nx_verified18(nx_account($V['eve'])) || (auth_account()['id'] ?? 0) === $U['adm'], 'weiterer Administrator: manuelle 18+-Freigabe abgelehnt');
$nx->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id IN (?, ?)')->execute([$V['ann'], $V['bob']]);
$botsso = function_exists('botsso_verified18') || (require_once $root . '/inc/modules/botsso.php');
t(botsso_verified18(user_load($U['ann'])) && !botsso_verified18(user_load($U['cat'])), 'Discord-/Webseiten-Tor (botsso_verified18) nutzt die gespeicherte Freigabe');

// ---------- M8: peer nur mit Bezug ----------
$tokBob = nx_device_token($V['bob'], 'Test');
t(!nx_peer_may_know($V['bob'], $V['ann']), 'peer: ohne Bezug keine Auskunft');
nx_contact_note($V['ann'], $V['bob'], 'msg');   // Ann hat Bob über das Relay erreicht
t(nx_peer_may_know($V['bob'], $V['ann']) && !nx_peer_may_know($V['ann'], $V['bob']), 'peer: Empfänger darf nach dem Absender fragen, nicht umgekehrt');

// ---------- Netz (SSRF) ----------
$GLOBALS['__net_resolve'] = function (string $h) { return ['public.example' => ['93.184.216.34'], 'v6.example' => ['2606:2800:220:1::1'], 'rebind.example' => ['93.184.216.34', '127.0.0.1'],
    'mapped.example' => ['::ffff:10.0.0.1'], 'cgnat.example' => ['100.64.1.2'], 'll6.example' => ['fe80::1'], 'redir.example' => ['93.184.216.35']][$h] ?? []; };
foreach (['http://127.0.0.1/', 'http://[::1]/', 'http://10.1.2.3/', 'http://169.254.169.254/latest/', 'http://rebind.example/', 'http://mapped.example/', 'http://cgnat.example/', 'http://ll6.example/',
          'http://localhost/', 'ftp://public.example/', 'http://user:pw@public.example/', 'http://public.example:6379/', 'http://[::ffff:127.0.0.1]/', 'http://0.0.0.0/'] as $u)
    t(!net_url_ok($u), 'SSRF: gesperrt ' . $u);
t(net_url_ok('https://public.example/a.png') && net_url_ok('http://v6.example/'), 'SSRF: öffentliche IPv4/IPv6 erlaubt');
$seen = [];
$GLOBALS['__net_http'] = function ($m, $url, $ip) use (&$seen) { $seen[] = $url . '@' . $ip;
    if (strpos($url, 'redir.example') !== false) return ['code' => 302, 'headers' => ['location' => 'http://127.0.0.1:18092/health'], 'body' => ''];
    if (strpos($url, '/hop') !== false) return ['code' => 301, 'headers' => ['location' => '/ziel'], 'body' => ''];
    return ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => 'OK'];
};
$r = net_fetch('http://redir.example/bild.png');
t($r['code'] === 0 && $r['error'] !== '' && count($seen) === 1, 'SSRF: Weiterleitung auf eine interne Adresse wird nicht abgerufen');
$seen = []; $r = net_fetch('https://public.example/hop');
t($r['code'] === 200 && $r['url'] === 'https://public.example/ziel' && $seen === ['https://public.example/hop@93.184.216.34', 'https://public.example/ziel@93.184.216.34'], 'SSRF: relative Weiterleitung neu geprüft, IP festgenagelt');
$r = net_fetch_multi(['a' => ['url' => 'http://redir.example/x'], 'b' => ['url' => 'https://public.example/ok'], 'c' => ['url' => 'http://10.0.0.1/']]);
t($r['a']['code'] === 0 && $r['b']['code'] === 200 && $r['c']['code'] === 0, 'SSRF: parallele Abrufe (Feeds/Link-Check) mit demselben Schutz');
require_once $root . '/inc/modules/posters.php';
putenv('PS_ALLOW_LOCAL');
t(!ps_url_allowed('http://rebind.example/x.png') && ps_url_allowed('https://public.example/x.png'), 'Poster-Bildlink: IPv4+IPv6, DNS-Rebinding-Ziel gesperrt');
t(throws(fn() => ps_fetch('http://redir.example/x.png')), 'Poster-Bildlink: Weiterleitung nach intern abgelehnt');
require_once $root . '/inc/modules/nsfw.php';
$r = nsfw_fetch_image('https://static1.e621.net/x.png');
t($r[3] !== '' || $r[0] === '', 'NSFW-Bilder: Ziel ohne Freigabe (DNS-Mock kennt den Host nicht) wird nicht geladen');
$GLOBALS['__net_resolve'] = fn($h) => ['static1.e621.net' => ['93.184.216.40'], 'evil.example' => ['93.184.216.41']][$h] ?? [];
$GLOBALS['__net_http'] = fn($m, $u) => strpos($u, 'e621') !== false ? ['code' => 302, 'headers' => ['location' => 'https://evil.example/x.png'], 'body' => ''] : ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => 'x'];
$r = nsfw_fetch_image('https://static1.e621.net/x.png');
t($r[0] === '' && $r[2] === 0, 'NSFW-Bilder: Freigabeliste gilt auch nach einer Weiterleitung');
unset($GLOBALS['__net_resolve'], $GLOBALS['__net_http']);

// ---------- CSRF-Filter ----------
$tokS = csrf_token_for('abcdefghijklmnopqrstuvwx');
$_SERVER['HTTP_HOST'] = 'gn.test';
$html = '<html><head><title>x</title></head><body><form method="post" action="admin.php"><input name="a"></form><form method=POST action="https://evil.example/x"></form><form method="get"></form><FORM METHOD="post"></FORM></body></html>';
$out = csrf_inject($html, $tokS);
t(substr_count($out, 'name="_csrf"') === 2 && strpos($out, '<meta name="csrf-token" content="' . $tokS . '">') !== false && strpos($out, 'assets/js/csrf.js') !== false, 'CSRF: Token in eigene POST-Formulare (auch GROSS), Meta + Skript im Kopf');
t(strpos($out, 'https://evil.example/x"><input type="hidden" name="_csrf"') === false, 'CSRF: nie an fremde Formular-Ziele');
t(csrf_inject('{"html":"<form method=\"post\">"}', $tokS) === '{"html":"<form method=\"post\">"}', 'CSRF: JSON wird nie verändert');
t($tokS !== csrf_token_for('abcdefghijklmnopqrstuvwy') && strlen($tokS) >= 40, 'CSRF: Token je Sitzung verschieden');
$hl = implode("\n", websec_header_list(true));
t(strpos($hl, "frame-ancestors 'self'") !== false && strpos($hl, 'X-Frame-Options: SAMEORIGIN') !== false && strpos($hl, 'includeSubDomains') !== false && strpos($hl, 'Permissions-Policy:') !== false
    && strpos($hl, 'nosniff') !== false && strpos($hl, 'Content-Security-Policy-Report-Only:') !== false, 'Header: frame-ancestors, XFO, HSTS mit Subdomains, Permissions-Policy, nosniff, CSP (Report-Only)');
t(strpos(implode("\n", websec_header_list(false)), 'Strict-Transport') === false, 'Header: HSTS nur über HTTPS');

// ---------- Login-Bremse je Konto ----------
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$name = 's94cat' . $tag;
for ($i = 0; $i < AUTH_ACC_FREE; $i++) { $_SERVER['REMOTE_ADDR'] = '198.51.100.' . ($i + 1); auth_login($name, 'falsch', false); }
$_SERVER['REMOTE_ADDR'] = '198.51.100.200';
t(auth_account_wait($name) > 0 && auth_login($name, 'Test-Passwort-123!', false) === false, 'Login: nach vielen Fehlversuchen von verschiedenen IPs ist das Konto gebremst (auch richtiges Passwort wartet)');
$db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([auth_acc_key($name)]);
t(auth_account_wait($name) === 0, 'Login: nach Ablauf der Bremse wieder möglich');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$db->exec('DELETE FROM login_attempts');

// ---------- Server-Aufträge: Step-up + Server-Code ----------
require_once $root . '/inc/admin/server_tab.php';
t(!sv_critical('ssh_key_add') && !sv_critical('update'), 'Server: zusätzliche Bestätigung ist standardmäßig aus (Besitzerin, 9.5.3)');
set_setting('server_stepup', '1');
t(sv_critical('ssh_key_add') && sv_critical('update') && sv_critical('restart:nginx') && !sv_critical('backup') && !sv_critical('logs'), 'Server: eingeschaltet braucht alles Verändernde Bestätigung, nur Backup/Prüfung/Protokolle nicht');
$agent = (string)root_src($root);
t(strpos($agent, "ok, why = superuser_ok(by)") !== false && strpos($agent, "    ok, why = admin_ok(act, arg, otp)   # alle anderen") !== false && strpos($agent, "ok, why, fgnote = job_allowed(act, arg, by, otp, appr, rid)") !== false && strpos($agent, "if not os.path.exists(OTP_KEY): return False") !== false && strpos($agent, "PLAIN = {'backup', 'check', 'watchdog', 'logs', 'backup_verify'}") !== false, 'Agent prüft den Server-Code für normale Admins selbst (ohne Schlüssel keine Aufträge von ihnen); Superuser frei (Besitzerin, 2026-12-05)');

// ---------- HTTP ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg)); $saveVrc();
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__nx_vrc_mock"] = function ($who, $path) { $m = json_decode(file_get_contents(' . var_export($tmp . '/vrc.json', true) . '), true); $k = (strpos($who, "self:") === 0 ? $who : "service") . $path; if (!isset($m[$k])) throw new NxError("VRChat-Profil nicht abrufbar: 404"); return $m[$k]; };'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 13))); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["nexusacct.php", "toyrelay.php", "me.php", "admin.php", "nsfw.php", "medien.php", "nexus.php", "collab.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true): array {
    global $port;
    if ($csrf) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$api = fn(string $a, array $body, string $q = 'a') => req('/nexusacct.php?' . $q . '=' . $a, '', json_encode($body), ['Content-Type: application/json']);
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; @unlink($jar); req('/__testlogin/' . $U[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    rl_reset();
    $r = $api('register', ['vrc_id' => $V['cat'], 'name' => 'x', 'device' => 'y']);
    t($r['code'] === 410 && !isset($r['json']['token']) && str_contains((string)$r['json']['error'], 'aktualisieren'), 'HTTP: a=register → 410 mit deutschem Hinweis, kein Token');
    $r = $api('link_start', ['vrc_id' => $V['cat'], 'name' => 'Cat', 'device' => 'PC'], 'act');
    t($r['code'] === 200 && preg_match('/^GN-/', (string)($r['json']['code'] ?? '')), 'HTTP: act=link_start → Code');
    $code = (string)$r['json']['code'];
    $r = $api('link_finish', ['vrc_id' => $V['cat'], 'code' => $code, 'device' => 'PC'], 'act');
    t($r['code'] === 400 && !isset($r['json']['token']), 'HTTP: act=link_finish ohne Code im Profil → kein Token');
    $vrc['service/users/' . $V['cat']]['bio'] = 'Mein Code: ' . $code; $saveVrc();
    $r = $api('link_finish', ['vrc_id' => $V['cat'], 'code' => $code, 'device' => 'PC'], 'act');
    t($r['code'] === 200 && preg_match('/^[0-9a-f]{64}$/', (string)($r['json']['token'] ?? '')) && ($r['json']['account']['vrc_id'] ?? '') === $V['cat'], 'HTTP: act=link_finish mit Code in der Bio → Token (64 hex) + Konto');
    $tokCat = (string)$r['json']['token'];
    $r = $api('age', ['token' => $tokCat, 'status' => '18+']);
    t($r['code'] === 200 && empty($r['json']['account']['verified18']) && !empty($r['json']['ignored']), 'HTTP: a=age wird ignoriert (keine Freigabe)');
    // peer
    $r = $api('peer', ['token' => $tokBob, 'uid' => $V['cat']]);
    t($r['code'] === 200 && $r['json']['nsfw'] === false && $r['json']['known'] === false, 'HTTP: peer auf eine fremde ID ohne Bezug → keine Auskunft');
    $r = $api('peer', ['token' => $tokBob, 'uid' => $V['ann']]);
    t($r['code'] === 200 && $r['json']['nsfw'] === true && $r['json']['known'] === true, 'HTTP: peer auf eine Person, die mir geschrieben hat → Auskunft');
    $r = $api('peer', ['token' => $tokCat, 'uid' => $V['ann']]);
    t($r['code'] === 400, 'HTTP: peer nur, wenn man selbst Verified 18+ mit NSFW ist');
    // toyrelay: Absender vom Server, Felder ts/nonce/hmac unverändert
    @mkdir(DATA_DIR . '/../data', 0700, true);
    $boxB = tb_hash($V['bob']);
    $tr = fn(string $a, array $b) => req('/toyrelay.php?a=' . $a, '', json_encode($b), ['Content-Type: application/json']);
    $tr('poll', ['token' => $tokBob, 'to' => $boxB, 'key' => str_repeat('k', 40)]);
    $msg = json_encode(['v' => 1, 'from' => $V['eve'], 'to' => $V['bob'], 'ts' => 1700000000, 'nonce' => 'n-1', 'hmac' => 'abc123', 'c' => 'set', 'a' => ['lv' => 0.5]]);
    $r = $tr('send', ['token' => $tokAnn, 'to' => $boxB, 'msg' => $msg]);
    $p = $tr('poll', ['token' => $tokBob, 'to' => $boxB, 'key' => str_repeat('k', 40)]);
    $m = json_decode((string)($p['json']['msgs'][0] ?? ''), true);
    t($r['code'] === 200 && ($m['from'] ?? '') === $V['ann'] && $m['ts'] === 1700000000 && $m['nonce'] === 'n-1' && $m['hmac'] === 'abc123' && $m['a']['lv'] === 0.5, 'toyrelay: „from“ = angemeldetes Konto (Angabe verworfen), ts/nonce/hmac unverändert');
    t($tr('send', ['token' => $tokAnn, 'to' => $boxB, 'msg' => 'kein json'])['code'] === 400, 'toyrelay: Nachricht muss ein JSON-Objekt sein');
    t($tr('poll', ['token' => $tokAnn, 'to' => $boxB, 'key' => str_repeat('k', 40)])['code'] === 403, 'toyrelay: fremden Briefkasten abholen verboten');
    // CSRF über HTTP
    $ja = $login('ann');
    $r = req('/me.php', $ja, ['tab' => 'age', 'action' => 'age18'], $same, false);
    t($r['code'] === 403 && str_contains($r['body'], 'abgelehnt'), 'CSRF: POST mit Sitzung, aber ohne Token → 403');
    $r = req('/me.php', $ja, ['tab' => 'age', 'action' => 'age18'], ['Origin: https://evil.example']);
    t($r['code'] === 403, 'CSRF: fremde Herkunft → 403 (auch mit Token)');
    $r = req('/me.php?tab=age', $ja);
    t($r['code'] === 200 && str_contains($r['body'], 'id="age"') && str_contains($r['body'], '18+ über VRChat bestätigen') && str_contains($r['body'], 'name="_csrf"') && str_contains($r['body'], 'name="csrf-token"'), 'Profil: Karte „18+ über VRChat bestätigen“ (#age), Formular mit Token');
    t(str_contains($r['head'], "frame-ancestors 'self'") && stripos($r['head'], 'X-Frame-Options: SAMEORIGIN') !== false && stripos($r['head'], 'X-Content-Type-Options: nosniff') !== false, 'Header kommen auf jeder Seite');
    $nx->prepare("UPDATE nexus_accounts SET age_until = 0, age_src = '', age_checked = 0 WHERE vrc_id = ?")->execute([$V['ann']]);
    $r = req('/me.php', $ja, ['tab' => 'age', 'action' => 'age18'], $same);
    t($r['code'] === 200 && str_contains($r['body'], 'Verified 18+ bestätigt') && nx_verified18(nx_account($V['ann'])), 'Profil: Klick mit Token → Verified 18+ (VRChat-Mock)');
    $r = req('/me.php', '', ['tab' => 'age', 'action' => 'age18'], [], false);
    t($r['code'] !== 200 || !str_contains($r['body'], 'bestätigt'), 'Gast ohne Origin/Referer: keine Aktion');
    // NSFW-Galerie: Recht + Klick reichen nicht
    $rid = (int)$db->query('SELECT role_id FROM users WHERE id = ' . (int)$U['cat'])->fetchColumn();
    foreach (['nsfw.browse', 'vrcx.access'] as $pp) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $pp]);
    set_setting('nsfw_age_' . $U['cat'], date('c'));
    $jc = $login('cat');
    set_setting('media_mode_' . $U['cat'], 'nsfw');
    $r = req('/nsfw.php', $jc); $r2 = req('/medien.php?modus=nsfw', $jc);
    t($r['code'] === 302 && !str_contains($r['head'], 'modus=nsfw') && $r2['code'] === 200 && !str_contains($r2['body'], 'nsData') && !str_contains($r2['body'], 'role="switch"') && !str_contains($r2['body'], 'ageForm'),
      'Medien: mit Recht + Altersklick, aber ohne Verified 18+ → nur SFW (kein Schalter, keine Galerie)');
    $jb = $login('bob'); $db->prepare('UPDATE users SET role_id = ? WHERE id = ?')->execute([$rid, $U['bob']]);
    set_setting('nsfw_age_' . $U['bob'], date('c')); set_setting('media_mode_' . $U['bob'], 'nsfw');
    $r = req('/nsfw.php', $jb); $r2 = req('/medien.php', $jb);
    t($r['code'] === 302 && str_contains($r['head'], 'medien.php?modus=nsfw') && $r2['code'] === 200 && str_contains($r2['body'], 'id="nsData"'), 'Medien: mit Verified 18+ (und NSFW an) NSFW-Modus offen; nsfw.php leitet dorthin');
    // Browser-Fernsteuerung: nur Stopp
    $r = req('/nexus.php', $jb, ['act' => 'nxp_toy_send', 'target' => 'self', 'c' => 'set', 'lv' => '0.5'], $same);
    t(str_contains($r['body'], 'signierten Schl'), 'Browser-Fernsteuerung: Steuerbefehle abgelehnt (deutscher Hinweis)');
    $r = req('/nexus.php', $jb, ['act' => 'nxp_toy_send', 'target' => 'self', 'c' => 'stop'], $same);
    t(!str_contains($r['body'], 'signierten Schlüsseln später'), 'Browser-Fernsteuerung: Stopp geht weiterhin');
    // Server-Aufträge: ohne Step-up abgelehnt
    $jo = $login('adm');
    $r = req('/admin.php', $jo, ['tab' => 'server', 'action' => 'sv_do', 'do' => 'ssh_key_add', 'arg' => 'ssh-ed25519 ' . str_repeat('A', 68) . ' test', 'otp' => '123456'], $same);
    t(str_contains(urldecode($r['head']), 'nur Superuser'), 'Admin → Server: ohne Superuser-Eintrag – SSH-Schlüssel abgelehnt (nur Superuser, auch mit Server-Code)');
    $r = req('/admin.php', $jo, ['tab' => 'server', 'action' => 'sv_reauth', 'password' => 'Test-Passwort-123!', 'code' => '123456'], $same);
    t(str_contains(urldecode($r['head']), 'Zwei-Faktor'), 'Admin → Server: Bestätigung nur mit eingerichteter 2FA');
} finally {
    proc_terminate($proc);
}
if ($fails) echo @file_get_contents($tmp . '/srv.log');
echo ($fails ? "✖ $fails von $n fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
