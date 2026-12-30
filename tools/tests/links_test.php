<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔗 GhostLinks (inc/modules/ghostlinks.php, l.php, links.php, Zentrale, Migration 34): Rechte, Zielprüfung, Schleifen, Ablauf, Höchstzahl,
 * Passwort-Bremse, Links mit Altersprüfung (Gast/Bot/Verified), Zähler ohne Personenbezug, Melden, Moderation, fremde Links, CSRF,
 * Konto-Löschung/Export. Aufrufe über php -S (Router spielt die nginx-Parameter der Kurz-Domain nach). Nur Attrappen.
 *   php tools/tests/links_test.php          (SQLite)
 *   php tools/ci/my.php tools/tests/links_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnlinks-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.90';
$_SERVER['HTTP_HOST'] = 'site-test.de'; $_SERVER['SCRIPT_NAME'] = '/links.php';
putenv('GN_LINKS_HOST=gnlabs-kurz.de'); putenv('GN_LINKS_SITE=https://site-test.de');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/ghostlinks.php';
require_once $root . '/inc/admin/ghostlinks_tab.php';
require_once __DIR__ . '/_2fa.php';
require_once __DIR__ . '/_csrf.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$why = function (callable $f): string { try { $f(); return ''; } catch (GlError $e) { return $e->getMessage() ?: '?'; } };

// ---------- Migration ----------
t(!array_diff(['gl_links', 'gl_days', 'gl_marks', 'gl_held', 'gl_quota', 'gl_reports'], db_tables($db)) && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 34, 'Migration 34 (' . $engine . ')');
$db->exec('PRAGMA user_version = 32'); site_migrate($db);
t((int)$db->query('PRAGMA user_version')->fetchColumn() === SITE_SCHEMA_VERSION, 'Migration ab Stand 32 wiederholbar');
foreach (['gl_links', 'gl_days', 'gl_marks', 'gl_held', 'gl_quota', 'gl_reports'] as $tb) $db->exec('DROP TABLE ' . $tb);
$db->exec('PRAGMA user_version = 33'); site_migrate($db);
t(in_array('gl_reports', db_tables($db), true) && (int)$db->query('PRAGMA user_version')->fetchColumn() === SITE_SCHEMA_VERSION, 'Migration ab Stand 33 legt die Tabellen an');

$PW = 'Test-Passwort-123!';
$mem = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied'");
$owner = auth_create('besitzerin', $PW, 1, 'Besitzerin');
$admin = auth_create('admin2', $PW, 1, 'Admin Zwei');
$anna = auth_create('anna', $PW, $mem, 'Anna');
$bert = auth_create('bert', $PW, $mem, 'Bert');
$rootU = auth_create('wurzel', $PW, $mem, 'Root');
file_put_contents(SV_SUPERUSERS_FILE, "wurzel\n");
$U = fn(int $id) => user_load($id);
$give = function (int $uid, string $p) use ($db) { $db->prepare('INSERT OR REPLACE INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, ?, NULL, ?, ?, NULL)')->execute([$uid, $p, '', time()]); };

// ---------- Rechte ----------
t(!in_array('ghostlinks.create', $U($anna)['permissions'], true) && !in_array('ghostlinks.manage', $U($anna)['permissions'], true), 'Mitglied: keine GhostLinks-Rechte');
t(!in_array('ghostlinks.create', $U($admin)['permissions'], true), 'Systemrolle Admin bekommt ghostlinks.create nicht von selbst');
t(in_array('ghostlinks.create', $U($owner)['permissions'], true) && in_array('ghostlinks.create', $U($rootU)['permissions'], true), 'Besitzerin und RootAdmin haben es');
t(in_array('ghostlinks.create', ROLE_ROOT_GRANT_PERMS, true) && !uperm_needs_2fa('ghostlinks.create') && uperm_needs_2fa('ghostlinks.manage'), 'nur RootAdmin vergibt; create ohne, manage mit 2FA-Pflicht');
t(str_contains($why(fn() => gl_create($U($anna), ['target' => 'https://example.org/'])), 'Recht'), 'ohne Recht kein Link');
$give($anna, 'ghostlinks.create');
t(in_array('ghostlinks.create', $U($anna)['permissions'], true), 'Einzelrecht wirkt (ohne 2FA)');
$give($bert, 'ghostlinks.create');

// ---------- Zielprüfung ----------
$bad = ['', 'javascript:alert(1)', 'ftp://example.org/', 'data:text/html,x', '//example.org', 'https://', 'https://user:pw@example.org/', 'https://good.de@evil.de/', 'https://example.org\\@evil.de/',
    "https://exa\nmple.org/", "https://example.org/a b", 'http://localhost/', 'http://localhost./', 'http://127.0.0.1/', 'http://127.1/', 'http://2130706433/', 'http://0x7f000001/', 'http://0177.0.0.1/', 'http://10.0.0.5/', 'http://192.168.1.1/',
    'http://169.254.169.254/latest/', 'http://100.64.0.1/', 'http://0.0.0.0/', 'http://[::1]/', 'http://[::ffff:127.0.0.1]/', 'http://[fe80::1]/', 'http://[fd00::1]/', 'http://intranet/', 'http://router.lan/', 'http://x.internal/',
    'http://printer.local/', 'http://127.0.0.1.nip.io/', 'http://app.localtest.me/', 'https://bit.ly/abc', 'https://www.tinyurl.com/x', 'https://gnlabs-kurz.de/abc', 'https://www.gnlabs-kurz.de/abc', 'https://site-test.de/l.php?c=abc',
    'https://site-test.de/l/abc', 'https://site-test.de/x/../l/abc', 'https://site-test.de/%6C.php?c=a', 'https://example.org:99999/', 'https://exa%6dple.org/', 'https://exa mple.org', 'https://-a.de/', 'https://ex..de/', 'https://' . str_repeat('a', 2100) . '.de/'];
foreach ($bad as $u) t($why(fn() => gl_target_check($u)) !== '', 'abgelehnt: ' . substr(json_encode($u), 0, 70));
foreach (['https://example.org', 'HTTP://Example.ORG:8080/pfad?q=1#x', 'https://93.184.216.34/x', 'https://site-test.de/event.php?id=3', 'https://xn--bcher-kva.de/'] as $u) t($why(fn() => gl_target_check($u)) === '', 'erlaubt: ' . $u);
t(gl_target_check('https://bücher.de/ä?q=ü')['url'] === 'https://xn--bcher-kva.de/%C3%A4?q=%C3%BC', 'IDN wird Punycode, Pfad kodiert');
t(gl_target_check('HTTPS://Example.org./A')['url'] === 'https://example.org/A', 'Schema/Host klein, Punkt am Ende weg');
set_setting('ghostlinks_blocklist', "boese.de\n*/phish/*");
t($why(fn() => gl_target_check('https://sub.boese.de/x')) !== '' && $why(fn() => gl_target_check('https://ok.de/phish/login')) !== '' && $why(fn() => gl_target_check('https://gut.de/')) === '', 'Sperrliste: Domain und Muster');
set_setting('ghostlinks_blocklist', '');
foreach (['https://site-test.de/g18.php', 'https://site-test.de/g18.php/x', 'https://site-test.de/a/%67%318.php', 'https://site-test.de/medien.php?mode=nsfw', 'https://darkroom.site-test.de/', 'https://www.site-test.de/chat18.php'] as $u) t(gl_target_check($u)['adult'], 'eigene 18+-Seite erkannt: ' . $u);
set_setting('domains_cfg', json_encode(['main' => 'site-test.de', 'domains' => [['host' => 'neben-test.de', 'mode' => 'redirect']]]));
t($why(fn() => gl_target_check('https://neben-test.de/l/abc')) !== '' && $why(fn() => gl_target_check('https://www.neben-test.de/l.php?c=abc')) !== '' && gl_target_check('https://neben-test.de/g18.php')['adult'] && gl_target_check('https://www.darkroom.site-test.de/')['adult'], 'Neben-Domains und Unterdomains zählen als eigene Adressen (Schleife, 18+)');
set_setting('domains_cfg', '');
t(!gl_target_check('https://site-test.de/medien.php')['adult'] && !gl_target_check('https://example.org/g18.php')['adult'], 'SFW-Medien und fremde Seiten nicht automatisch 18+');

// ---------- Anlegen / Kürzel ----------
$a = gl_create($U($anna), ['target' => 'https://example.org/eins', 'code' => 'Mein-Link_1', 'title' => 'Geheimer Titel']);
t($a['code'] === 'mein-link_1' && (int)$a['approved'] === 0, 'eigenes Kürzel (klein), neues Konto nicht freigegeben');
$r = gl_create($U($anna), ['target' => 'https://example.org/zwei']);
t((bool)preg_match('/^[abcdefghijkmnpqrstuvwxyz23456789]{7}$/', $r['code']), 'Zufallskürzel 7 Zeichen ohne 0/1/l/o: ' . $r['code']);
foreach (['ab', 'a b', '-abc', 'admin', 'adm1n', 'Im-pressum', 'ghost_links', 'x-nazi-x', str_repeat('a', 41), 'mein-link_1'] as $c)
    t($why(fn() => gl_create($U($anna), ['target' => 'https://example.org/', 'code' => $c])) !== '', 'Kürzel abgelehnt: ' . $c);
t($why(fn() => gl_create($U($owner), ['target' => 'https://example.org/', 'code' => 'hilfe'])) === '', 'Besitzerin darf reservierte Wörter');
set_setting('ghostlinks_day', '3');
gl_create($U($anna), ['target' => 'https://example.org/3']);
t(str_contains($why(fn() => gl_create($U($anna), ['target' => 'https://example.org/4'])), 'Tagesgrenze') && $why(fn() => gl_create($U($owner), ['target' => 'https://example.org/4'])) === '', 'Tagesgrenze (nicht für Besitzerin)');
set_setting('ghostlinks_day', '1000');
t($why(fn() => gl_create($U($anna), ['target' => 'https://example.org/', 'expires' => '2000-01-01T00:00'])) !== '' && $why(fn() => gl_create($U($anna), ['target' => 'https://example.org/', 'password' => 'ab'])) !== ''
  && $why(fn() => gl_create($U($anna), ['target' => 'https://example.org/', 'marks' => 'a b€'])) !== '', 'Ablauf in der Vergangenheit / kurzes Passwort / falsche Kennung abgelehnt');
t((int)gl_create($U($anna), ['target' => 'https://example.org/', 'adult' => '1'])['adult'] === 0, '18+ setzen wirkt nur für Personen, die selbst durchs Tor kommen');
t((int)gl_create($U($anna), ['target' => 'https://site-test.de/g18.php', 'code' => 'eigen18'])['adult'] === 1, 'Ziel auf eigene 18+-Seite → automatisch 18+');

// ---------- fremde Links ----------
t($why(fn() => gl_update($U($bert), (int)$a['id'], ['target' => 'https://evil.de/'])) !== '' && $why(fn() => gl_toggle($U($bert), (int)$a['id'])) !== '' && $why(fn() => gl_delete($U($bert), (int)$a['id'])) !== ''
  && gl_find('mein-link_1')['target'] === 'https://example.org/eins', 'fremde Links nicht änder-/löschbar');
$db->prepare('UPDATE gl_links SET approved = 1 WHERE id = ?')->execute([$a['id']]);
gl_update($U($anna), (int)$a['id'], ['target' => 'https://example.org/neu', 'active' => '1', 'marks' => 'plakat1']);
t(gl_find('mein-link_1')['target'] === 'https://example.org/neu' && (int)gl_find('mein-link_1')['approved'] === 0, 'Ziel geändert → Freigabe wieder offen');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostLinks: Ziel geändert'") === 1, 'Zielwechsel im Audit');

// ---------- Server: l.php und links.php ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . '$_SERVER["GN_LINKS_HOST"] = "gnlabs-kurz.de"; $_SERVER["GN_LINKS_SITE"] = "https://site-test.de"; chdir(' . var_export($root, true) . ');'
    . '$p = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . 'if (str_starts_with((string)($_SERVER["HTTP_HOST"] ?? ""), "gnlabs-kurz.de")) {'   // wie der nginx-Block: nur diese Wege
    . '  $_SERVER["GN_LINKS_SHORT"] = "1"; $_SERVER["SCRIPT_NAME"] = "/l.php"; $_SERVER["GN_LINKS_VIEW"] = $p === "/_melden" ? "melden" : ""; $_SERVER["GN_LINKS_CODE"] = ""; $_SERVER["GN_LINKS_PLUS"] = "";'
    . '  if (preg_match("#^/([A-Za-z0-9][A-Za-z0-9_-]{2,39})(\\+?)/?$#", $p, $m)) { $_SERVER["GN_LINKS_CODE"] = $m[1]; $_SERVER["GN_LINKS_PLUS"] = $m[2]; } elseif (preg_match("#^/([A-Za-z0-9]{2,30})\\.php$#", $p, $m)) { $_SERVER["GN_LINKS_VIEW"] = "seite"; $_SERVER["GN_LINKS_CODE"] = $m[1]; } elseif ($p !== "/" && $p !== "/_melden") { http_response_code(404); exit; }'
    . '  require "l.php"; exit; }'
    . 'if (!in_array($p, ["/l.php", "/links.php", "/login"], true)) { http_response_code(404); exit; }'
    . '$_SERVER["SCRIPT_NAME"] = $p === "/login" ? "/admin.php" : $p;'
    . 'if ($p === "/login") { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; auth_session(); if (!empty($_GET["pwonly"])) { auth_start_session(user_load((int)$_GET["as"])); exit("ok"); } test_2fa_login((int)$_GET["as"]); exit("ok"); }'
    . 'require substr($p, 1);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$PC = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'; $PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148'; $BOT = 'Discordbot/2.0';
/** @return array{0:int,1:array<string,string>,2:string} */
$get = function (string $path, array $o = []) use ($port, $tmp, $PC): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $h = ['Host: ' . ($o['host'] ?? 'site-test.de')];
    $jar = isset($o['as']) ? $tmp . '/jar' . $o['as'] : '';
    if (!empty($o['csrf']) && $jar !== '') $h = array_merge($h, test_csrf_hdr($jar));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => array_merge($h, $o['headers'] ?? []), CURLOPT_USERAGENT => $o['ua'] ?? $PC]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
    if (isset($o['post'])) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($o['post']));
    if (!empty($o['head'])) curl_setopt($ch, CURLOPT_NOBODY, true);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $len = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $hd = [];
    foreach (explode("\n", substr($r, 0, $len)) as $l) if (str_contains($l, ':')) { [$k, $v] = explode(':', $l, 2); $k = strtolower(trim($k)); $hd[$k] = isset($hd[$k]) ? $hd[$k] . ', ' . trim($v) : trim($v); }
    return [$code, $hd, substr($r, $len)];
};
session_write_close();
$short = ['host' => 'gnlabs-kurz.de'];
$db->exec("UPDATE gl_links SET approved = 1 WHERE code = 'mein-link_1'");

[$c, $h, $b] = $get('/mein-link_1', $short);
t($c === 302 && $h['location'] === 'https://example.org/neu' && $h['referrer-policy'] === 'no-referrer' && str_contains($h['x-robots-tag'], 'noindex') && str_contains($h['cache-control'], 'no-store') && !isset($h['set-cookie']), 'Kurz-Domain: 302 mit Schutz-Kopfzeilen, kein Cookie');
t($get('/MEIN-LINK_1', $short)[0] === 302 && $get('/l.php?c=mein-link_1')[0] === 302, 'Großschreibung und Hauptdomain (l.php?c=)');
$loc = fn(string $p) => (function (array $r) { return $r[0] . ' ' . ($r[1]['location'] ?? '') . (isset($r[1]['set-cookie']) ? ' COOKIE' : ''); })($get($p, $short));
foreach (['/' => 'links.php', '/index.php' => '', '/home' => '', '/HOME' => '', '/home+' => '', '/downloads' => 'downloads.php', '/Roadmap.php' => 'Roadmap.php', '/datenschutz.php' => 'datenschutz.php', '/links.php' => 'links.php'] as $p => $z)
    t($loc($p) === '302 https://site-test.de/' . $z, 'Kurz-Domain: ' . $p . ' → Webseite /' . $z . ' (' . $loc($p) . ')');
foreach (GL_SEITEN as $w => $z) if ($z !== '' && (!is_file($root . '/' . strtok($z, '?')) || in_array($z, GL_ADULT_PAGES, true))) t(false, 'Feste Seite fehlt oder ist geschützt: ' . $w);
t(gl_code_reserved('home') && gl_code_reserved('h0me') && gl_seite('mein-link_1') === null, 'feste Wörter sind für andere reserviert');
$db->exec("UPDATE gl_links SET code = 'home' WHERE code = 'mein-link_1'");
t($loc('/home') === '302 https://example.org/neu' && $loc('/home.php') === '302 https://site-test.de/', 'ein eigener Kurzlink gleichen Namens geht vor, /home.php bleibt die Webseite');
$db->exec("UPDATE gl_links SET code = 'mein-link_1' WHERE code = 'home'");
foreach (['/admin.php', '/l.php', '/g18.php', '/mein.php', '/inc/core/site.php', '/data/', '/.git/config'] as $p) t($get($p, $short)[0] === 404, 'Kurz-Domain liefert nichts anderes: ' . $p);
[$c, , $b] = $get('/_melden', $short);
t($c === 200 && str_contains($b, 'Link melden') && str_contains($b, 'impressum.php') && str_contains($b, 'datenschutz.php') && str_contains($b, '/_melden') && !str_contains($b, 'gn-nav') && !str_contains($b, '<script'), 'Meldeseite der Kurz-Domain schlicht, ohne Menü und Skripte');
[$c, $h, $b] = $get('/gibtsnicht', $short);
t($c === 404 && str_contains($b, 'nicht verfügbar') && !isset($h['location']), 'unbekannt: 404 neutral');
[$c, , $b] = $get('/mein-link_1+', $short);
t($c === 200 && str_contains($b, 'https://example.org/neu') && str_contains($b, '_melden?code=mein-link_1') && !str_contains($b, 'Geheimer Titel'), 'Vorschau mit „+“: Ziel + Melden, kein Titel');
// Zähler
$db->exec('DELETE FROM gl_days'); $db->exec('UPDATE gl_links SET hits = 0');
$get('/mein-link_1', $short); $get('/mein-link_1', $short + ['ua' => $PHONE]); $get('/mein-link_1', $short + ['ua' => $BOT]); $get('/mein-link_1?q=plakat1', $short); $get('/mein-link_1?q=fremd', $short); $get('/mein-link_1', $short + ['head' => true]);
$s = gl_stats([(int)$a['id']])[(int)$a['id']];
t($s['d'] === 3 && $s['m'] === 1 && $s['b'] === 1 && $s['marks'] === ['plakat1' => 1] && (int)gl_find('mein-link_1')['hits'] === 4, 'Zähler je Tag/Geräteart, nur eigene Kennungen, Bot und HEAD nicht mitgezählt');
$dump = '';
foreach (['gl_days', 'gl_marks', 'gl_links', 'gl_reports', 'gl_quota'] as $tb) $dump .= json_encode($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, '203.0.113') && !str_contains($dump, '127.0.0.1') && !str_contains($dump, 'Mozilla') && !str_contains($dump, 'Discordbot'), 'keine IP, keine Browser-Kennung in den Tabellen');

// Ablauf, Höchstzahl, aus, gesperrtes Konto
$exp = gl_create($U($owner), ['target' => 'https://example.org/x', 'code' => 'ablauf']);
$db->exec("UPDATE gl_links SET expires = " . (time() - 5) . " WHERE code = 'ablauf'");
t($get('/ablauf', $short)[0] === 410, 'abgelaufen: 410');
gl_create($U($owner), ['target' => 'https://example.org/einmal', 'code' => 'einmal', 'max_hits' => 1]);
[$c, , $b] = $get('/einmal', $short + ['ua' => $BOT]);
t($c === 200 && !str_contains($b, 'example.org'), 'Höchstzahl: Bot sieht kein Ziel und verbraucht nichts');
[$c, $h] = $get('/einmal', $short + ['head' => true]);
t($c === 200 && !isset($h['location']), 'Höchstzahl: HEAD leitet nicht weiter');
t(!str_contains($get('/einmal+', $short)[2], 'example.org'), 'Höchstzahl: Vorschau zeigt das Ziel nicht');
t($get('/einmal', $short)[0] === 302 && $get('/einmal', $short)[0] === 410 && !str_contains($get('/einmal+', $short)[2], 'example.org'), 'einmal weiter, dann 410');
gl_create($U($owner), ['target' => 'https://example.org/aus', 'code' => 'ausgeschaltet']);
gl_toggle($U($owner), (int)gl_find('ausgeschaltet')['id']);
t($get('/ausgeschaltet', $short)[0] === 404, 'ausgeschaltet: 404');
$db->exec('UPDATE users SET active = 0 WHERE id = ' . $anna);
t($get('/mein-link_1', $short)[0] === 410, 'gesperrtes Konto: Links liefern nicht mehr');
$db->exec('UPDATE users SET active = 1 WHERE id = ' . $anna);
$db->exec("UPDATE users SET expires_at = '2020-01-01 00:00:00' WHERE id = " . $anna);
t($get('/mein-link_1', $short)[0] === 410, 'abgelaufenes Konto: ebenso');
$db->exec('UPDATE users SET expires_at = NULL WHERE id = ' . $anna);

// Vorschau für neue Konten
$db->exec("UPDATE gl_links SET approved = 0 WHERE code = 'mein-link_1'");
[$c, $h, $b] = $get('/mein-link_1', $short);
t($c === 200 && !isset($h['location']) && str_contains($b, 'https://example.org/neu') && str_contains($b, 'href="https://example.org/neu"'), 'neues Konto: erst Vorschau, „Zum Ziel“ führt direkt hin');
[$c, $h] = $get('/mein-link_1?ok=1&p=0', $short);
t($c === 200 && !isset($h['location']) && $get('/l.php?c=mein-link_1&ok=1')[0] === 200, '… keine Angabe in der Adresse überspringt die Vorschau');
set_setting('ghostlinks_new', '0');
t($get('/mein-link_1', $short)[0] === 302, 'in der Zentrale abschaltbar');
set_setting('ghostlinks_new', '1');
$db->exec("UPDATE users SET created_at = '2020-01-01 00:00:00' WHERE id = " . $anna);
t($get('/mein-link_1', $short)[0] === 302, 'altes Konto: direkt');
$db->exec("UPDATE users SET created_at = '" . date('Y-m-d H:i:s') . "' WHERE id = " . $anna);
$db->exec("UPDATE gl_links SET approved = 1 WHERE code = 'mein-link_1'");

// Symbol der Ziel-Webseite: eigene Adresse, zählt nicht als Aufruf, Ziel wird dabei nicht verraten
$hits = (int)$one("SELECT hits FROM gl_links WHERE code = 'mein-link_1'");
foreach (['/mein-link_1?icon=1' => $short, '/l.php?c=mein-link_1&icon=1' => [], '/gibtsnicht?icon=1' => $short] as $pth => $o) {
    [$c, $h, $b] = $get($pth, $o);
    t($c === 200 && $h['content-type'] === 'image/svg+xml' && $h['x-content-type-options'] === 'nosniff' && str_contains($h['content-security-policy'], 'sandbox') && !isset($h['location']) && !isset($h['set-cookie']) && !str_contains($b, 'example.org'), 'Symbol-Adresse: ' . $pth);
}
t((int)$one("SELECT hits FROM gl_links WHERE code = 'mein-link_1'") === $hits, 'Symbol-Abruf zählt nicht');

// Passwort + Bremse
gl_create($U($owner), ['target' => 'https://example.org/pw-ziel', 'code' => 'geschuetzt', 'password' => 'sesam-oeffne']);
t(!str_contains((string)gl_find('geschuetzt')['pass_hash'], 'sesam'), 'Passwort nur gehasht');
[$c, , $b] = $get('/geschuetzt', $short);
t($c === 200 && str_contains($b, 'type="password"') && !str_contains($b, 'pw-ziel'), 'Passwortfrage ohne Ziel');
t(!str_contains($get('/geschuetzt+', $short)[2], 'pw-ziel'), 'Vorschau zeigt das Ziel nicht ohne Passwort');
[$c, , $b] = $get('/geschuetzt', $short + ['post' => ['password' => 'falsch']]);
t($c === 403 && !str_contains($b, 'pw-ziel'), 'falsches Passwort');
[$c, $h] = $get('/geschuetzt', $short + ['post' => ['password' => 'sesam-oeffne']]);
t($c === 303 && $h['location'] === 'https://example.org/pw-ziel', 'richtiges Passwort: weiter');
$codes = [];
for ($i = 0; $i < 12; $i++) $codes[] = $get('/geschuetzt', $short + ['post' => ['password' => 'nein' . $i]])[0];
[$c, $h] = $get('/geschuetzt', $short + ['post' => ['password' => 'sesam-oeffne']]);
t(in_array(429, $codes, true) && $c === 429 && !isset($h['location']), 'Bremse greift, auch das richtige Passwort wartet');

// Links mit Altersprüfung
gl_create($U($owner), ['target' => 'https://example.org/erwachsenenziel', 'code' => 'ab-achtzehn-x', 'title' => 'Heikler Titel', 'adult' => '1']);
if (!(int)gl_find('ab-achtzehn-x')['adult']) $db->exec("UPDATE gl_links SET adult = 1 WHERE code = 'ab-achtzehn-x'");
$clean = fn(string $b) => !str_contains($b, 'erwachsenenziel') && !str_contains($b, 'Heikler') && !preg_match('/18\+|Verified|NSFW|Erwachsene|Altersprüf/i', $b);
foreach (['/ab-achtzehn-x', '/ab-achtzehn-x+'] as $p) foreach ([$PC, $BOT] as $ua) { [$c, $h, $b] = $get($p, $short + ['ua' => $ua]); t($c === 200 && !isset($h['location']) && $clean($b) && str_contains($b, 'https://site-test.de/l.php?w=ab-achtzehn-x'), 'nur neutrale Seite: ' . $p . ($ua === $BOT ? ' (Bot)' : '')); }
[$c, $h, $b] = $get('/l.php?c=ab-achtzehn-x');
t($c === 200 && !isset($h['location']) && $clean($b), 'Hauptdomain ?c=: ebenso');
[$c, $h, $b] = $get('/l.php?w=ab-achtzehn-x');
t($c === 200 && !isset($h['location']) && $clean($b) && str_contains($b, 'admin.php?next='), 'Gast auf ?w=: nur Anmelden');
$get('/login?as=' . $bert, ['as' => $bert]);
[$c, $h, $b] = $get('/l.php?w=ab-achtzehn-x', ['as' => $bert]);
t($c === 404 && !isset($h['location']) && $clean($b), 'angemeldet ohne Freischaltung: neutral, kein Ziel');
$get('/login?as=' . $owner, ['as' => $owner]);
require_once $root . '/inc/modules/age18acc.php'; acc18_set_nsfw($U($owner), true);
[$c, $h] = $get('/l.php?w=ab-achtzehn-x', ['as' => $owner]);
t($c === 302 && ($h['location'] ?? '') === 'https://example.org/erwachsenenziel', 'durchs Tor (Besitzerin mit eigenem Schalter): weiter');
$bo = $get('/links.php', ['as' => $owner])[2];
t(str_contains($bo, 'erwachsenenziel') && str_contains($bo, 'Heikler Titel'), 'Meine Links: eigene 18+-Einzelheiten bei offenem Tor');
acc18_set_nsfw($U($owner), false);
$bo = $get('/links.php', ['as' => $owner])[2]; $id18 = (int)gl_find('ab-achtzehn-x')['id'];
t(str_contains($bo, 'ab-achtzehn-x') && !str_contains($bo, 'erwachsenenziel') && !str_contains($bo, 'Heikler'), '… bei geschlossenem Tor weder Ziel noch Titel (auch nicht im Formular)');
t(!isset($get('/l.php?w=ab-achtzehn-x', ['as' => $owner])[1]['location']), '… und keine Weiterleitung');
t($why(fn() => gl_update($U($owner), $id18, ['target' => 'https://example.org/x', 'active' => '1'])) !== '' && !str_contains(json_encode(gl_export_user($owner)), 'erwachsenenziel'), '… nicht bearbeitbar, Export neutral');

// Melden
$db->exec('DELETE FROM gl_reports');
array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: []);
[$c, , $b] = $get('/_melden?code=mein-link_1', $short);
t($c === 200 && str_contains($b, 'name="reason"') && !str_contains($b, 'example.org'), 'Meldeformular ohne Konto, ohne Ziel');
t($get('/_melden', $short)[1]['referrer-policy'] === 'same-origin' && $get('/l.php?melden=1')[1]['referrer-policy'] === 'same-origin', 'Meldeformular: der Browser sendet seine Herkunft mit (sonst „Origin: null“ → abgelehnt)');
t($get('/_melden', $short + ['post' => ['code' => 'mein-link_1', 'reason' => 'spam'], 'headers' => ['Origin: null']])[0] === 403, 'Herkunft „null“ abgelehnt');
[$c] = $get('/_melden', $short + ['post' => ['code' => 'https://gnlabs-kurz.de/mein-link_1+', 'reason' => 'phishing', 'note' => 'Verdächtig']]);
t($c === 200 && (int)$one('SELECT COUNT(*) FROM gl_reports') === 1, 'Meldung gespeichert');
t($get('/_melden', $short + ['post' => ['code' => 'gibtsnicht', 'reason' => 'spam']])[0] === 200 && (int)$one('SELECT COUNT(*) FROM gl_reports') === 1, 'unbekanntes Kürzel: gleiche Antwort, nichts gespeichert');
t($get('/_melden', $short + ['post' => ['code' => 'mein-link_1', 'reason' => 'spam'], 'headers' => ['Origin: https://evil.test']])[0] === 403, 'fremde Herkunft abgelehnt');
for ($i = 0; $i < 8; $i++) $last = $get('/_melden', $short + ['post' => ['code' => 'mein-link_1', 'reason' => 'spam']])[0];
t($last === 429 && (int)$one('SELECT COUNT(*) FROM gl_reports') <= 5, 'Melde-Bremse');

array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: []);
$alogs = (int)$one('SELECT COUNT(*) FROM audit_log');
gl_report('mein-link_1', 'spam', '', '203.0.113.90');
t((int)$one('SELECT COUNT(*) FROM audit_log') === $alogs, 'Meldung: kein Protokoll-Eintrag mit IP-Adresse/Browser-Kennung');
t(gl_ip_key('2001:db8:1:2:aaaa::1') === gl_ip_key('2001:db8:1:2:bbbb::9') && gl_ip_key('2001:db8:1:3::1') !== gl_ip_key('2001:db8:1:2::1') && gl_ip_key('192.0.2.7') === '192.0.2.7', 'Bremse: IPv6 je /64');

// links.php: Gast, CSRF, fremde Links
[$c, $h, $b] = $get('/links.php');
t($c === 200 && str_contains($b, 'id="gl-gen"') && str_contains($b, 'gl-app.js') && !str_contains($b, 'name="action" value="create"') && !preg_match('~(Warning|Fatal error|Deprecated)</b>~', $b), 'Gast: Generator ohne Konto, keine Link-Formulare');
$src = (string)file_get_contents($root . '/links.php') . (string)file_get_contents($root . '/l.php');
t(!preg_match('/18\+|Verified|NSFW/i', $b) && !preg_match('/<script(?![^>]*\bsrc=)|\son(click|load|submit|change)=/i', $src), 'Gast: kein 18+-Hinweis; links.php/l.php ohne Inline-Skripte');
t(str_contains($h['permissions-policy'] ?? '', 'camera=(self)'), 'Kamera nur hier erlaubt');
$get('/login?as=' . $anna, ['as' => $anna]);
$bb = $get('/links.php', ['as' => $anna])[2];
t(str_contains($bb, 'value="create"') && str_contains($bb, 'gnlabs-kurz.de/mein-link_1') && !str_contains($bb, 'name="adult"'), 'Meine Links, ohne 18+-Häkchen für Nicht-Verified');
$before = (int)$one('SELECT COUNT(*) FROM gl_links');
[$c] = $get('/links.php', ['as' => $anna, 'post' => ['action' => 'create', 'target' => 'https://example.org/csrf']]);
t($c === 403 && (int)$one('SELECT COUNT(*) FROM gl_links') === $before, 'POST ohne CSRF: abgelehnt');
[$c] = $get('/links.php', ['as' => $anna, 'csrf' => true, 'post' => ['action' => 'create', 'target' => 'https://example.org/csrf', 'code' => 'mit-token']]);
t($c === 302 && gl_find('mit-token') !== null, 'mit CSRF-Token angelegt');
$get('/login?as=' . $bert, ['as' => $bert]);
$get('/links.php', ['as' => $bert, 'csrf' => true, 'post' => ['action' => 'delete', 'id' => (int)gl_find('mit-token')['id']]]);
t(gl_find('mit-token') !== null, 'fremder Link per Formular nicht löschbar');
t(($get('/links.php', ['post' => ['action' => 'create', 'target' => 'https://example.org/']])[0]) !== 200 && gl_find('mein-link_1') !== null, 'Gast-POST abgelehnt');

// ---------- Scanner: Artikel nachschlagen (Anbieter nur als Attrappe) ----------
require_once $root . '/inc/modules/gl_article.php';
require_once __DIR__ . '/_gl_art_fake.php';
[$c, $h, $b] = $get('/links.php', ['post' => ['action' => 'article', 'kind' => 'product', 'number' => '123'], 'headers' => ['Origin: https://evil.test']]);
t($c === 403 && str_contains($h['content-type'] ?? '', 'application/json') && (json_decode($b, true)['ok'] ?? null) === false, 'Endpunkt: fremde Herkunft abgelehnt');
[$c, , $b] = $get('/links.php', ['post' => ['action' => 'article', 'kind' => 'product', 'number' => '123'], 'headers' => ['Origin: https://site-test.de']]);
t($c === 400 && (json_decode($b, true)['ok'] ?? null) === false, 'Endpunkt: auch ohne Konto, ungültige Nummer → 400');
$get('/login?as=' . $anna, ['as' => $anna]);
t($get('/links.php', ['as' => $anna, 'post' => ['action' => 'article', 'kind' => 'product', 'number' => '123']])[0] === 403, 'Endpunkt: angemeldet nur mit CSRF-Token');
t($get('/links.php', ['as' => $anna, 'csrf' => true, 'post' => ['action' => 'article', 'kind' => 'product', 'number' => '123']])[0] === 400, 'Endpunkt: mit Token bis zur Nummernprüfung');
foreach (['article_search' => ['kind' => 'product', 'q' => 'ab'], 'article_similar' => ['number' => '123'], 'article_img' => ['number' => '123', 'kind' => 'front']] as $act => $args) {
    $post = ['action' => $act] + $args;
    t($get('/links.php', ['post' => $post, 'headers' => ['Origin: https://evil.test']])[0] === 403 && $get('/links.php', ['as' => $anna, 'post' => $post])[0] === 403
        && $get('/links.php', ['post' => $post, 'headers' => ['Origin: https://site-test.de']])[0] === 400, $act . ': Herkunftsprüfung wie beim Nachschlagen');
}

foreach (['reader.js' => '456a27a109cfc6019695f19de634e8aac9e92b0b984757036de467a3c4f31057', 'zxing_reader.wasm' => '98354cd653ca45dd875673c34ab4b0e995672f3eda758d6ab79a1ed8b77811f1'] as $f => $sum)
    t(hash_file('sha256', $root . '/assets/vendor/zxing-wasm-3.1.9/' . $f) === $sum, 'Bibliothek unverändert: ' . $f);
t(!preg_match('/\beval\(|new Function\(/', (string)file_get_contents($root . '/assets/vendor/zxing-wasm-3.1.9/reader.js')), 'Bibliothek ohne eval');
foreach (['4006381333931' => 'product', '96385074' => 'product', '0036000291452' => 'product', '9783446254190' => 'isbn'] as $num => $k) t(gl_art_valid($k, (string)$num), 'nachschlagbar: ' . $k . ' ' . $num);
foreach ([['product', '4006381333932'], ['product', '9783446254190'], ['product', '9771234567003'], ['product', "4006381333931\n"], ['product', '400638133393.'], ['isbn', '4006381333931'], ['isbn', '9790001012346'], ['x', '4006381333931'], ['product', '../../etc']] as [$k, $num]) t(!gl_art_valid($k, $num), 'abgelehnt: ' . $k . ' ' . json_encode($num));
$rates = fn() => array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: []);
$rates(); $GLOBALS['__gl_art_calls'] = [];
$r = gl_art_lookup('product', '4006381333931', null, '198.51.100.7');
$u0 = $GLOBALS['__gl_art_calls'][0] ?? '';
t($r['ok'] && $r['found'] && str_starts_with($r['data']['name'], 'Test-Aufstrich') && $r['data']['allergens'] === ['Milch', 'Schalenfrüchte'] && $r['data']['categories'] === ['Brotaufstriche', 'Hazelnut spreads'] && $r['data']['nutriscore'] === 'e', 'Produkt: Angaben aufbereitet, deutscher Name zuerst');
t(str_starts_with($u0, 'https://world.openfoodfacts.org/api/v2/product/4006381333931?product_type=all&')  && !str_contains($u0, '198.51') && !array_filter($GLOBALS['__gl_art_calls'], fn($u) => str_contains($u, 'images.')), 'Abruf: fester Host, nur die Nummer, noch kein Bildabruf');
$r2 = gl_art_lookup('product', '4006381333931', null, '198.51.100.8');
t($r2['found'] && count($GLOBALS['__gl_art_calls']) === 1, 'zweites Mal aus dem Zwischenspeicher');
gl_art_lookup('product', '4006381333931', null, '198.51.100.8', time() + 31 * 86400);
t(count($GLOBALS['__gl_art_calls']) === 2, 'gefunden: nach 30 Tagen neu');
$m = gl_art_lookup('product', '96385074', null, '198.51.100.9');
gl_art_lookup('product', '96385074', null, '198.51.100.9');
t($m['ok'] && !$m['found'] && count($GLOBALS['__gl_art_calls']) === 3, 'nicht gefunden: wird gemerkt');
gl_art_lookup('product', '96385074', null, '198.51.100.9', time() + 86401);
t(count($GLOBALS['__gl_art_calls']) === 4, '… aber nur einen Tag');
$r = gl_art_lookup('isbn', '9783446254190', null, '198.51.100.9');
t($r['found'] && $r['data']['title'] === 'Schnell, dein Leben : Roman' && $r['data']['author'] === 'Schenk, Sylvie' && $r['data']['year'] === '2016' && $r['data']['id'] === '1100000001', 'Buch aus der DNB-Antwort (gedruckte Ausgabe zuerst)');
t(str_starts_with(end($GLOBALS['__gl_art_calls']), 'https://services.dnb.de/sru/dnb?'), 'ISBN geht nur an die DNB');
t(gl_art_parse_dnb('<!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><x>&a;</x>') === null && gl_art_parse_dnb('kein xml') === null && gl_art_parse_dnb(gl_art_fake_dnb(false)) === [], 'DNB-Antwort: keine DTD, kaputt = Fehler, leer = nichts');
t(gl_art_parse_off(['status' => 1, 'product' => ['product_name' => "a\u{202e}b\x00c", 'nutriments' => ['fat_100g' => 'viel']]])['name'] === 'a b c', 'fremde Texte: Steuer- und Richtungszeichen raus');
$utf16 = "\xff\xfe" . mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x [<!ENTITY a "b">]>' . substr(gl_art_fake_dnb(true), 38), 'UTF-16LE', 'UTF-8');
t(gl_art_parse_dnb($utf16) === null, 'DNB: UTF-16 mit DTD abgelehnt');
t(gl_art_parse_dnb('<?xml version="1.0" encoding="ISO-8859-1"?>' . substr(gl_art_fake_dnb(true), 38)) === null, 'DNB: nur UTF-8');
$warns = 0; set_error_handler(function () use (&$warns) { $warns++; return true; });
$pt = gl_art_parse_off(['status' => 1, 'product' => ['product_type' => ['food'], 'product_name' => 'x']]);
restore_error_handler();
t($pt['type'] === 'food' && $warns === 0, 'product_type kein Text: ohne Warnung');
// Fristen ohne neue Anfrage (Aufgabe „glcache“)
require_once $root . '/inc/core/tasks.php';
foreach (glob(gl_art_cache_dir() . '/*') ?: [] as $f) unlink($f);
gl_art_cache_put('product', '1111111111116', ['found' => false, 'data' => null], time() - 90000);
gl_art_cache_put('product', '2222222222222', ['found' => false, 'data' => null], time() - 3000);
gl_art_cache_put('product', '3333333333338', ['found' => true, 'data' => ['name' => 'x']], time() - 29 * 86400);
gl_art_cache_put('product', '4444444444444', ['found' => true, 'data' => ['name' => 'x']], time() - 31 * 86400);
t(isset(TASKS['glcache']) && TASKS['glcache'][4] === true && TASKS['glcache'][3] <= 1440 && is_string(task_run('glcache')), 'Aufgabe „glcache“ (standardmäßig an, mindestens täglich)');
$left = array_map(fn($f) => substr(basename($f), 8, 1), glob(gl_art_cache_dir() . '/*') ?: []); sort($left);
t($left === ['2', '3'], 'Artikel: „nicht gefunden“ nach 1 Tag, „gefunden“ nach 30 Tagen gelöscht (' . implode('', $left) . ')');
$keep = $GLOBALS['__net_http'];
foreach (['https://evil.example.com/x', 'http://world.openfoodfacts.org/x', 'https://127.0.0.1/x', 'https://world.openfoodfacts.org.evil.de/x', 'https://world.openfoodfacts.org:8443/x'] as $i => $to) {
    $rates(); $hops = [];
    $GLOBALS['__net_http'] = function ($meth, $url) use (&$hops, $to) { $hops[] = $url; return ['code' => 302, 'headers' => ['location' => $to], 'body' => '']; };
    $r = gl_art_lookup('product', '5000112637922', null, '198.51.100.10');
    t(!$r['ok'] && $r['status'] === 502 && count($hops) === 1, 'Weiterleitung nicht verfolgt: ' . $to);
}
$rates(); $hops = [];
$GLOBALS['__net_http'] = function ($meth, $url) use (&$hops) { $hops[] = $url; return count($hops) === 1 ? ['code' => 302, 'headers' => ['location' => 'https://world.openbeautyfacts.org/api/v2/product/4005808803033'], 'body' => '']
    : ['code' => 200, 'headers' => [], 'body' => json_encode(['status' => 1, 'product' => ['product_type' => 'beauty', 'product_name' => 'Creme']])]; };
$r = gl_art_lookup('product', '4005808803033', null, '198.51.100.10');
t($r['ok'] && $r['found'] && $r['data']['type'] === 'beauty' && count($hops) === 2, 'Weiterleitung zur Schwester-Datenbank');
$GLOBALS['__net_resolve'] = fn() => ['10.0.0.5']; $hops = [];
t(!gl_art_lookup('product', '5000112637922', null, '198.51.100.11')['ok'] && !$hops, 'Anbieter löst auf interne Adresse auf: kein Abruf');
$GLOBALS['__net_resolve'] = fn() => ['93.184.216.34'];
$GLOBALS['__net_http'] = fn() => ['code' => 503, 'headers' => [], 'body' => '<html>'];
t(!gl_art_lookup('product', '5000112637922', null, '198.51.100.12')['ok'] && gl_art_cache_get('product', '5000112637922', time()) === null, 'Fehler des Anbieters wird nicht gemerkt');
$GLOBALS['__net_http'] = $keep;
$ean = function (int $i): string { $body = '200000000' . str_pad((string)$i, 3, '0', STR_PAD_LEFT); $sum = 0; foreach (str_split(strrev($body)) as $p => $d) $sum += (int)$d * ($p % 2 ? 1 : 3); return $body . ((10 - $sum % 10) % 10); };
$rates(); $GLOBALS['__gl_art_calls'] = []; $st = [];
for ($i = 0; $i < 20; $i++) $st[] = gl_art_lookup('product', $ean($i), null, '198.51.100.20')['ok'];
t(in_array(false, $st, true) && count($GLOBALS['__gl_art_calls']) <= 2 * GL_ART_FETCH_USER, 'Drosselung je Person');
$rates(); $GLOBALS['__gl_art_calls'] = []; $st = [];
for ($i = 20; $i < 40; $i++) $st[] = gl_art_lookup('product', $ean($i), null, '198.51.100.' . (100 + $i))['ok'];
t(in_array(false, $st, true) && count($GLOBALS['__gl_art_calls']) <= 2 * GL_ART_FETCH_ALL['off'] && GL_ART_FETCH_ALL['off'] * 2 < 15, 'Drosselung gesamt (unter der Grenze des Anbieters)');
$all = implode(' ', array_map('file_get_contents', glob(gl_art_cache_dir() . '/*') ?: []));
t(!str_contains($all, '198.51.100') && !str_contains($all, 'anna'), 'Zwischenspeicher ohne Personenbezug');
gl_art_cache_trim(time(), 3);
t(count(glob(gl_art_cache_dir() . '/*') ?: []) === 3, 'Zwischenspeicher begrenzt');
gl_art_cache_trim(time() + GL_ART_FOUND + 60);
t(!glob(gl_art_cache_dir() . '/*'), 'Abgelaufenes wird gelöscht');
// ---------- Scanner: alle Lesefunktionen ----------
$fake = function (): void { $GLOBALS['__gl_art_calls'] = []; };
$wipe = fn() => array_map('unlink', glob(gl_art_cache_dir() . '/*') ?: []);
$keep = $GLOBALS['__net_http'];
$rates(); $fake(); $wipe();
$d = gl_art_lookup('product', '4006381333931', null, '198.51.100.30')['data'];
t($d['generic'] === 'Nuss-Nougat-Creme "Test"' && $d['labels'] === ['Glutenfrei'] && $d['analysis'] === ['palm-oil', 'non-vegan', 'vegetarian'] && $d['additives'] === ['E322 – Lecithine'] && $d['nova'] === 4 && $d['ecoscore'] === 'd', 'Produkt: Entities dekodiert, Siegel, Ernährung, Zusatzstoffe, NOVA, Green-Score');
t($d['levels'] === [['fat', 'high'], ['sugars', 'high'], ['salt', 'low']] && $d['serving'] === '15 g' && $d['completeness'] === 68 && $d['modified'] === 1780758133 && $d['countries'] === ['Deutschland', 'Österreich'] && $d['stores'] === 'Testmarkt, Beispielladen' && $d['made_in'] === 'Deutschland', 'Ampel, Portion, Vollständigkeit, Herkunft, Länder, Läden');
$nu = []; foreach ($d['nutrition'] as $row) $nu[$row['l']] = $row;
t($nu['Calcium']['u'] === 'mg' && $nu['Calcium']['a'] == 120 && $nu['Vitamin D']['u'] === 'µg' && $nu['Vitamin D']['a'] == 2.5 && $nu['Koffein']['a'] == 32 && $nu['Alkohol']['u'] === '% vol' && $nu['Alkohol']['a'] == 1.2
    && $nu['davon Zucker']['c'] == 5 && $nu['davon Zucker']['a'] == 56.3 && $nu['Salz']['a'] == 0.107 && $nu['Energie']['b'] == 81, 'Einheiten: g→mg/µg, % vol, Portion und zubereitet getrennt');
t($d['images'] === ['front', 'ingredients', 'nutrition'] && !isset($d['img']) && !str_contains(json_encode($d), 'images.openfoodfacts'), 'Bildadressen gehen nie an den Browser');
$u = gl_art_lookup('product', '4260644048943', null, '198.51.100.31')['data'];
t($u['name'] === 'Sirup "Vegan" & mehr' && $u['unreadable'] === true && str_contains($u['ingredients'], '"Une syrup') && $u['analysis'] === [] && $u['additives'] === [] && $u['nova'] === 0 && $u['sweeteners'] === 0 && $u['labels'] === ['Vegan'], 'unlesbare Zutaten: nichts daraus Abgeleitetes');
$bad = fn(array $p) => gl_art_parse_off(['status' => 1, 'product' => $p]);
t($bad(['ingredients_n' => 2, 'unknown_ingredients_n' => 2])['unreadable'] === false && $bad(['ingredients_n' => 5, 'unknown_ingredients_n' => 3])['unreadable'] === true && $bad(['ingredients_n' => 5, 'unknown_ingredients_n' => 2])['unreadable'] === false, 'Grenze: ab 3 Zutaten und 60 % unbekannt');
$warns = 0; set_error_handler(function () use (&$warns) { $warns++; return true; });
$junk = [null, true, 7, 'x', [], [[1]], ['a' => ['b']], -1, 1e300, "\xff"];
foreach (explode(',', GL_ART_OFF_FIELDS) as $f) foreach ($junk as $v) gl_art_parse_off(['status' => 1, 'product' => [$f => $v]]);
foreach ($junk as $v) { gl_art_parse_off(['status' => $v, 'product' => $v]); gl_art_parse_hits(['products' => $v]); gl_art_parse_hits(['products' => [['code' => $v, 'product_name' => $v, 'brands' => $v]]]); }
$kj = $bad(['nutriments' => ['calcium_100g' => 'x', 'fat_100g' => -1, 'iron_100g' => [1], 'zinc_100g' => 1e9, 'salt_100g' => '0.5']]);
restore_error_handler();
t($warns === 0 && count($kj['nutrition']) === 1 && $kj['nutrition'][0]['a'] == 0.5, 'kaputte und falsche Typen: keine Warnung, nur gültige Zahlen (' . $warns . ')');
t($bad(['image_front_url' => 'https://evil.example/images/products/1.jpg', 'image_ingredients_url' => 'https://images.openfoodfacts.org/images/products/../../x.jpg', 'image_nutrition_url' => 'https://images.openfoodfacts.org/images/products/1/a.svg'])['img'] === []
    && gl_art_img_url('http://images.openfoodfacts.org/images/products/1/a.jpg') === '' && gl_art_img_url("https://images.openfoodfacts.org/images/products/1/a.jpg\n") === '' && gl_art_img_url('https://images.openfoodfacts.org:8443/images/products/1/a.jpg') === '', 'Bildadresse: nur die vier Bild-Server, https, kein SVG');

// DNB (MARC21)
$b = gl_art_lookup('isbn', '9783446254190', null, '198.51.100.32')['data'];
t($b['edition'] === '1. Auflage' && $b['series'] === ['Testreihe (7)'] && $b['extent'] === '160 Seiten' && $b['language'] === 'Deutsch' && $b['translated_from'] === 'Französisch' && $b['subjects'] === ['Frankreich'] && $b['ddc'] === ['830', 'B']
    && $b['description'] === 'Ein Buch & seine Geschichte.' && $b['contributors'] === ['Muster, Erika (Übersetzer)'] && $b['editions'] === ['9783446254206'] && $b['publisher'] === 'Hanser, Carl', 'Buch: Umfang, Sprache, Ausgabe, Reihe, Schlagwörter, Inhalt');
t(count($b['links']) === 1 && str_starts_with($b['links'][0]['url'], 'https://deposit.dnb.de/'), 'Buch: Verweise nur auf die DNB, https');
t(gl_art_marc_text("\u{0098}Die\u{009c} Verwandlung") === 'Die Verwandlung', 'Nichtsortierzeichen entfernt');
t(gl_art_parse_dnb('<?xml version="1.0" encoding="UTF-8"?><searchRetrieveResponse xmlns="http://www.loc.gov/zing/srw/"><diagnostics/></searchRetrieveResponse>') === null, 'DNB: Fehlerdiagnose = Fehler');

// Verpackung, Sprachen, Sortierung
$pk = gl_art_packaging(['en:jar: clear glass (recycle in glass bin)', 'en:jar: clear glass (recycle)', 'en:lid: plastic (recycle in sorting bin)', 'en:zz thing: unobtainium', 'Glas']);
t(count($pk) === 4 && $pk[0] === ['f' => ['Glasgefäß', true], 'm' => ['Weißglas', true], 'w' => [['in den Altglascontainer', true]]] && $pk[1]['w'] === [['in die Wertstofftonne', true]] && $pk[2]['f'] === ['zz thing', false] && $pk[2]['m'] === ['unobtainium', false] && $pk[3]['f'] === ['Glas', false], 'Verpackung: deutsch, zusammengefasst, Unbekanntes unverändert');
$marc = fn(string $lang, bool $online = false, string $year = '2016', string $idn = '100000001') => gl_art_fake_marc('Momo', '9783446254190', $idn, $online, $lang, $year);
$parse = fn(string ...$r) => gl_art_parse_dnb_list('<?xml version="1.0" encoding="UTF-8"?><searchRetrieveResponse xmlns="http://www.loc.gov/zing/srw/"><numberOfRecords>1</numberOfRecords><records>' . implode('', $r) . '</records></searchRetrieveResponse>');
t($parse($marc('lav'))[0]['language'] === 'Lettisch' && $parse($marc('qqq'))[0]['language'] === '', 'Sprache: lav bekannt, Unbekanntes weggelassen');
$h = gl_art_book_hits($parse($marc('ukr', false, '2024'), $marc('ger', true, '2025'), $marc('ger', false, '2001'), $marc('cze', false, '2023'), $marc('ger', false, '2020')));
t(array_map(fn($b) => ($b['german'] ? 'de' : $b['language']) . ($b['online'] ? ' online ' : ' ') . $b['year'], $h) === ['de 2020', 'de 2001', 'de online 2025', 'Ukrainisch 2024', 'Tschechisch 2023'], 'Buchsuche: deutsch zuerst, gedruckt vor online, neueste zuerst');

// CQL-Maskierung
t(gl_art_cql('Kafka Verwandlung') === '(tit="Kafka" or per="Kafka") and (tit="Verwandlung" or per="Verwandlung") and mat=books', 'CQL: je Wort Titel oder Person');
$evil = gl_art_cql('x" or num=1 and tit="* ? ^ \\ ( ) = <> sortby');
$rest = preg_replace('/\(tit="([\p{L}\p{M}\p{N}]+)" or per="\1"\)/u', 'W', $evil);
t(preg_match('/^W( and W)* and mat=books$/D', (string)$rest) === 1, 'CQL: Sonderzeichen können die Abfrage nicht verändern');
t(gl_art_cql('"*()') === '' && substr_count(gl_art_cql(str_repeat('wort ', 30)), 'tit=') === 8, 'CQL: leer bzw. höchstens 8 Wörter');

// Suche
$rates(); $fake(); $wipe();
$r = gl_art_search('product', '  Nuss Geheimwort  ', null, '198.51.100.40');
t($r['ok'] && count($r['hits']) === 2 && $r['hits'][1]['number'] === '96385074' && $r['hits'][1]['name'] === 'Zweiter "Aufstrich"' && str_starts_with($GLOBALS['__gl_art_calls'][0], 'https://world.openfoodfacts.org/cgi/search.pl?search_terms=Nuss%20Geheimwort&search_simple=1&'), 'Produktsuche: Treffer, nur gültige Nummern');
gl_art_search('product', 'nuss geheimwort', null, '198.51.100.41');
$all = implode(' ', array_map('file_get_contents', glob(gl_art_cache_dir() . '/*') ?: [])) . implode(' ', array_map('basename', glob(gl_art_cache_dir() . '/*') ?: []));
t(count($GLOBALS['__gl_art_calls']) === 1 && stripos($all, 'geheimwort') === false && !str_contains($all, '198.51'), 'Suche: zwischengespeichert nur unter Prüfsumme, ohne Begriff und Person');
$sk = gl_art_key('product|nuss geheimwort');
t(gl_art_cache_get('qproduct', $sk, time()) !== null && gl_art_cache_get('qproduct', $sk, time() + GL_ART_SEARCH_TTL + 1) === null, 'Suche: nur 1 Tag');
foreach (['ab', '  a  ', str_repeat('x', 81), "\xff\xfe\xfd"] as $q) t(!gl_art_search('product', $q, null, '198.51.100.42')['ok'], 'Suchbegriff abgelehnt (' . strlen($q) . ' Byte)');
t(!gl_art_search('x', 'abcdef', null, '198.51.100.42')['ok'] && !gl_art_search('book', '"""***', null, '198.51.100.42')['ok'], 'falsche Art bzw. nur Sonderzeichen');
$r = gl_art_search('book', 'Schenk Leben', null, '198.51.100.43');
t($r['ok'] && count($r['hits']) === 1 && $r['hits'][0]['isbn'] === '9783446254190' && $r['hits'][0]['id'] === '1100000001' && str_contains(rawurldecode($GLOBALS['__gl_art_calls'][count($GLOBALS['__gl_art_calls']) - 2]), '(tit="Schenk" or per="Schenk") and (tit="Leben" or per="Leben") and mat=books and spr=ger&'), 'Buchsuche: je Ausgabe einmal, zuerst deutschsprachig gefragt');
t(!str_contains(rawurldecode(end($GLOBALS['__gl_art_calls'])), 'spr='), 'Buchsuche: wenige deutsche Treffer, dann alle Sprachen dazu');
$rates(); $fake(); $st = [];
for ($i = 0; $i < 12; $i++) $st[] = gl_art_search('product', 'begriff ' . $i, null, '198.51.100.' . (50 + $i))['ok'];
t(in_array(false, $st, true) && count($GLOBALS['__gl_art_calls']) <= 2 * GL_ART_SEARCH_ALL && 2 * GL_ART_SEARCH_ALL < 10, 'Suchbremse gesamt unter der Grenze des Anbieters');
$rates(); $fake(); $st = [];
for ($i = 0; $i < 12; $i++) $st[] = gl_art_search('book', 'begriff ' . $i, null, '198.51.100.70')['ok'];
t(in_array(false, $st, true) && count($GLOBALS['__gl_art_calls']) <= 2 * GL_ART_SEARCH_USER, 'Suchbremse je Person');

// Ähnliche
$rates(); $fake(); $wipe();
t(!gl_art_similar('4006381333931', null, '198.51.100.80')['ok'] && !$GLOBALS['__gl_art_calls'], 'Ähnliche: erst nach dem Nachschlagen, ohne Abruf');
gl_art_lookup('product', '4006381333931', null, '198.51.100.80'); $fake();
$r = gl_art_similar('4006381333931', null, '198.51.100.80');
$q = rawurldecode($GLOBALS['__gl_art_calls'][0] ?? '');
t($r['ok'] && array_column($r['hits'], 'number') === ['96385074'] && str_contains($q, '/api/v2/search?categories_tags=en:cocoa-spreads&nutrition_grades_tags=a|b|c|d&countries_tags=en:germany&'), 'Ähnliche: Vergleichskategorie, in Deutschland verkauft, nur besser, ohne sich selbst');
$rates(); $fake(); array_map('unlink', glob(gl_art_cache_dir() . '/q*') ?: []);
$GLOBALS['__net_http'] = function ($m, $url) use ($keep) { if (str_contains($url, '/api/v2/search')) { $GLOBALS['__gl_art_calls'][] = $url; return ['code' => 503, 'headers' => [], 'body' => '<html>']; } return $keep($m, $url, '', [], ''); };
$r = gl_art_similar('4006381333931', null, '198.51.100.81');
t($r['ok'] && count($r['hits']) === 1 && count($GLOBALS['__gl_art_calls']) === 2 && str_contains($GLOBALS['__gl_art_calls'][1], '/cgi/search.pl?tagtype_0=categories') && str_contains(rawurldecode($GLOBALS['__gl_art_calls'][1]), 'tagtype_1=countries&tag_contains_1=contains&tag_1=en:germany'), 'Ähnliche: Ausweichweg, wenn die v2-Suche abweist');
$rates(); $fake(); array_map('unlink', glob(gl_art_cache_dir() . '/q*') ?: []);
$GLOBALS['__net_http'] = function ($m, $url) { $GLOBALS['__gl_art_calls'][] = $url; return ['code' => 200, 'headers' => [], 'body' => '{"count":0,"products":[]}']; };
$r = gl_art_similar('4006381333931', null, '198.51.100.82');
t($r['ok'] && $r['hits'] === [] && count($GLOBALS['__gl_art_calls']) <= 2, 'Ähnliche: ohne Treffer höchstens eine Stufe höher');
$GLOBALS['__net_http'] = $keep;
t(gl_art_parse_hits(['products' => [['code' => '96385074', 'product_name' => ' ']]]) === [], 'Treffer ohne Namen werden nicht gezeigt');
$up = fn($c) => gl_art_parse_off(['status' => 1, 'product' => ['categories_tags' => ['en:a-b', 'en:c-d', 'en:e-f'], 'compared_to_category' => $c]])['category_up'];
t($up('en:e-f') === 'en:c-d' && $up('en:a-b') === '' && $up('en:x-y') === '', 'Nächsthöhere Kategorie nur aus der Rangfolge');
// genaue Kategorie leer → höhere wird gefragt
$rates(); $fake(); array_map('unlink', glob(gl_art_cache_dir() . '/q*') ?: []);
$pc = gl_art_cache_get('product', '4006381333931', time()); $pc['data']['category'] = 'en:genau'; $pc['data']['category_up'] = 'en:hoeher'; gl_art_cache_put('product', '4006381333931', ['found' => true, 'data' => $pc['data']], time());
$GLOBALS['__net_http'] = function ($m, $url) use ($keep) { if (str_contains($url, 'genau')) { $GLOBALS['__gl_art_calls'][] = $url; return ['code' => 200, 'headers' => [], 'body' => '{"count":0,"products":[]}']; } return $keep($m, $url, '', [], ''); };
$r = gl_art_similar('4006381333931', null, '198.51.100.83');
t($r['ok'] && count($r['hits']) === 1 && count($GLOBALS['__gl_art_calls']) === 2 && str_contains($GLOBALS['__gl_art_calls'][1], 'hoeher'), 'Ähnliche: genaue Kategorie ohne Besseres, dann eine Stufe höher');
$GLOBALS['__net_http'] = $keep;
$cat = fn($c) => gl_art_parse_off(['status' => 1, 'product' => ['categories_tags' => ['en:a-b', 'en:c-d'], 'compared_to_category' => $c]])['category'];
t($cat('en:x-y') === 'en:x-y' && $cat('x" &') === 'en:c-d' && $cat(['en:x-y']) === 'en:c-d' && $cat(null) === 'en:c-d', 'Kategorie: Vergleichskategorie nur als gültiger Tag');
$GLOBALS['__net_http'] = $keep;

// Bilder
$rates(); $fake(); array_map('unlink', glob(gl_art_img_dir() . '/*') ?: []);
t(!gl_art_image('96385074', 'front', null, '198.51.100.90')['ok'] && !$GLOBALS['__gl_art_calls'], 'Bild: ohne nachgeschlagenes Produkt kein Abruf');
foreach ([['4006381333931', 'back'], ['4006381333931', '../front'], ['https://evil.example/x.jpg', 'front'], ['4006381333932', 'front']] as [$num, $kind]) t(gl_art_image($num, $kind, null, '198.51.100.90')['status'] === 400, 'Bild: abgelehnt ' . $num . ' ' . $kind);
$r = gl_art_image('4006381333931', 'front', null, '198.51.100.90');
t($r['ok'] && $r['type'] === 'image/jpeg' && str_starts_with($r['body'], "\xff\xd8\xff") && count($GLOBALS['__gl_art_calls']) === 1 && $GLOBALS['__gl_art_calls'][0] === 'https://images.openfoodfacts.org/images/products/400/638/133/3931/front_de.1.400.jpg', 'Bild: geholt, neu gezeichnet');
t(gl_art_image('4006381333931', 'front', null, '198.51.100.90')['ok'] && count($GLOBALS['__gl_art_calls']) === 1, 'Bild: zweites Mal aus dem Zwischenspeicher');
$jpg = gl_art_fake_jpeg();
foreach (['SVG' => '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>', 'HTML' => '<html>', 'GIF' => "GIF89a\x01\x00\x01\x00\x00\x00\x00;", 'zu groß' => $jpg . str_repeat('x', GL_ART_IMG_MAX), 'kaputt' => "\xff\xd8\xffxxxx"] as $name => $body) {
    $rates(); array_map('unlink', glob(gl_art_img_dir() . '/*') ?: []);
    $GLOBALS['__net_http'] = fn() => ['code' => 200, 'headers' => ['content-type' => 'image/jpeg'], 'body' => $body];
    $r = gl_art_image('4006381333931', 'front', null, '198.51.100.91');
    t(!$r['ok'] && !glob(gl_art_img_dir() . '/*'), 'Bild abgelehnt: ' . $name);
}
$rates(); $hops = [];
$GLOBALS['__net_http'] = function ($m, $url) use (&$hops) { $hops[] = $url; return ['code' => 302, 'headers' => ['location' => 'https://images.openfoodfacts.org/x.jpg'], 'body' => '']; };
t(!gl_art_image('4006381333931', 'front', null, '198.51.100.92')['ok'] && count($hops) === 1, 'Bild: keine Weiterleitung');
$GLOBALS['__net_resolve'] = fn() => ['10.0.0.5']; $hops = [];
t(!gl_art_image('4006381333931', 'front', null, '198.51.100.92')['ok'] && !$hops, 'Bild: interne Adresse, kein Abruf');
$GLOBALS['__net_resolve'] = fn() => ['93.184.216.34']; $GLOBALS['__net_http'] = $keep;
gl_art_cache_put('product', '4006381333931', ['found' => true, 'data' => ['img' => ['front' => 'https://evil.example/a.jpg']]], time()); $fake(); $rates();
t(gl_art_image('4006381333931', 'front', null, '198.51.100.93')['status'] === 404 && !$GLOBALS['__gl_art_calls'], 'Bild: fremder Host selbst aus dem Zwischenspeicher nicht');
$rates(); $st = [];
for ($i = 0; $i <= GL_ART_IMG_ASK_USER; $i++) $st[] = gl_art_image('4006381333931', 'front', null, '198.51.100.94')['status'] ?? 200;
t(end($st) === 429, 'Bild: Bremse je Person');
@mkdir(gl_art_img_dir(), 0700, true);
array_map('unlink', glob(gl_art_img_dir() . '/*') ?: []);
foreach (range(1, 5) as $i) { file_put_contents(gl_art_img_dir() . "/$i.jpg", str_repeat('x', 100)); touch(gl_art_img_dir() . "/$i.jpg", time() - 100 + $i); }
file_put_contents(gl_art_img_dir() . '/alt.jpg', 'x'); touch(gl_art_img_dir() . '/alt.jpg', time() - GL_ART_FOUND - 60);
gl_art_img_trim(time(), 3, 1000);
$left = array_map('basename', glob(gl_art_img_dir() . '/*')); sort($left);
clearstatcache(); gl_art_img_trim(time(), 10, 200);
t($left === ['3.jpg', '4.jpg', '5.jpg'] && count(glob(gl_art_img_dir() . '/*')) === 2, 'Bildspeicher: Alter, Anzahl und Größe begrenzt (' . implode(' ', $left) . ')');

// alter Zwischenspeicher (ohne Aufbau-Nummer)
$rates(); $fake(); $wipe(); @mkdir(gl_art_cache_dir(), 0700, true);
file_put_contents(gl_art_cache_dir() . '/product_4006381333931.cache', json_encode(['found' => true, 'data' => ['name' => 'alt'], 'at' => time()]));
$r = gl_art_lookup('product', '4006381333931', null, '198.51.100.95');
t($r['ok'] && count($GLOBALS['__gl_art_calls']) === 1 && isset($r['data']['nutrition'][0]['l']), 'alter Eintrag: neu geholt');
file_put_contents(gl_art_cache_dir() . '/product_96385074.cache', json_encode(['found' => true, 'data' => ['name' => 'alt'], 'at' => time()]));
gl_art_cache_trim(time());
t(!is_file(gl_art_cache_dir() . '/product_96385074.cache') && is_file(gl_art_cache_dir() . '/product_4006381333931.cache'), 'Aufräumen: alter Aufbau weg');
$wipe();

unset($GLOBALS['__net_http'], $GLOBALS['__net_resolve']);
proc_terminate($proc); proc_close($proc);

// ---------- Moderation ----------
test_2fa_boot($tmp);
test_2fa_session($admin);
t(in_array('ghostlinks.manage', $U($admin)['permissions'], true), 'Admin-Rolle hat die Moderation');
t($why(fn() => gl_mod($U($anna), 'block', 'mein-link_1')) !== '', 'ohne Recht keine Moderation');
$msg = admin_gl_post('gl_mod', ['what' => 'block', 'ref' => 'https://gnlabs-kurz.de/mein-link_1'], $U($admin));
t((int)gl_find('mein-link_1')['blocked'] === 1 && (int)$one("SELECT COUNT(*) FROM gl_reports WHERE status = 'open'") === 0, 'sperren schließt Meldungen');
t($why(fn() => gl_delete($U($anna), (int)$a['id'])) !== '' && gl_state(gl_find('mein-link_1')) === 'blocked', 'Gesperrtes kann die Person nicht löschen');
$db->exec("UPDATE gl_links SET approved = 0 WHERE code = 'mit-token'");
t(str_contains(admin_gl_post('gl_mod', ['what' => 'approve', 'ref' => 'mit-token'], $U($admin)), 'https://example.org/csrf') && (int)gl_find('mit-token')['approved'] === 1, 'Freigabe nennt das freigegebene Ziel');
$give($bert, 'ghostlinks.manage');
gl_create($U($rootU), ['target' => 'https://example.org/', 'code' => 'vom-root']); gl_create($U($bert), ['target' => 'https://example.org/', 'code' => 'vom-bert']);
$db->prepare('INSERT INTO gl_links (code, user_id, target) VALUES (?, ?, ?)')->execute(['vom-admin', $admin, 'https://example.org/']);
$bm = ['permissions' => ['ghostlinks.create', 'ghostlinks.manage']] + $U($bert);
foreach (['geschuetzt' => 'Besitzerin', 'vom-root' => 'RootAdmin', 'vom-admin' => 'Admin', 'vom-bert' => 'eigener'] as $c1 => $who1) foreach (['block', 'user', 'delete', 'dismiss'] as $w1)
    if ($why(fn() => gl_mod($bm, $w1, $c1)) === '') t(false, 'Rang: ' . $w1 . ' an ' . $who1);
t(gl_find('geschuetzt') && !(int)gl_find('geschuetzt')['blocked'] && gl_find('vom-root') && gl_find('vom-admin') && $why(fn() => gl_mod($bm, 'dismiss', 'mit-token')) === '', 'Moderation: nie bei höherem Rang oder eigenen Links, sonst schon');
$lid1 = (int)gl_find('mit-token')['id']; site_db()->prepare("INSERT INTO gl_reports (link_id, code, reason, note, created, status, handled_by, handled_at) VALUES (?, 'mit-token', 'alt', '', 1, 'done', 1, ?), (?, 'mit-token', 'neu', '', 1, 'done', 1, ?)")->execute([$lid1, time() - 181 * 86400, $lid1, time() - 179 * 86400]);
gl_close_reports($lid1, 1);
t(site_db()->query("SELECT reason FROM gl_reports WHERE link_id = $lid1 AND reason IN ('alt', 'neu')")->fetchAll(PDO::FETCH_COLUMN) === ['neu'], 'Erledigte Meldungen werden nach 180 Tagen gelöscht');
t($why(fn() => gl_mod($U($admin), 'block', 'geschuetzt')) !== '' && $why(fn() => gl_mod($U($admin), 'block', 'vom-root')) !== '', 'auch Admins nicht bei Besitzerin/RootAdmin');
admin_gl_post('gl_mod', ['what' => 'user', 'ref' => 'mit-token'], $U($admin));
t((int)$one('SELECT COUNT(*) FROM gl_links WHERE user_id = ? AND blocked = 0', [$anna]) === 0, 'alle Links eines Kontos sperren');
admin_gl_post('gl_mod', ['what' => 'unblock', 'ref' => 'mit-token'], $U($admin));
admin_gl_post('gl_mod', ['what' => 'delete', 'ref' => 'mit-token'], $U($admin));
t(gl_find('mit-token') === null && !gl_code_free('mit-token') && gl_code_free('mit-token', time() + 91 * 86400), 'gelöschtes Kürzel 90 Tage gesperrt');
test_2fa_off();
$no = ''; try { admin_gl_post('gl_mod', ['what' => 'block', 'ref' => 'geschuetzt'], $U($admin)); } catch (InvalidArgumentException $e) { $no = $e->getMessage(); }
t(str_contains($no, 'Zwei-Faktor') && (int)gl_find('geschuetzt')['blocked'] === 0, 'Moderation nur mit 2FA-Anmeldung');
test_2fa_session($admin);
admin_gl_post('gl_settings', ['new' => '1', 'newdays' => '7', 'day' => '5', 'max' => '9', 'blocklist' => "Boese.de\n\nboese.de\nhttps://Schlimm.de/\nbücher.de\nhttps://teils.de/weg"], $U($admin));
t(setting('ghostlinks_blocklist') === "boese.de\nschlimm.de\nxn--bcher-kva.de\n*://teils.de/weg*" && $why(fn() => gl_target_check('https://www.schlimm.de/x')) !== '' && $why(fn() => gl_target_check('https://bücher.de/')) !== '' && $why(fn() => gl_target_check('https://teils.de/weg/2')) !== '' && $why(fn() => gl_target_check('https://teils.de/')) === '' && setting('ghostlinks_newdays') === '7', 'Regeln gespeichert');
gl_report('ab-achtzehn-x', 'jugend', 'Hinweis-mit-Inhalt', '203.0.113.91'); $db->exec('UPDATE gl_links SET updated = ' . (time() + 5) . " WHERE code = 'ab-achtzehn-x'");
ob_start(); admin_gl_view(); $v = ob_get_clean();
t(str_contains($v, 'Sperrliste') && !str_contains($v, 'erwachsenenziel') && !str_contains($v, 'Hinweis-mit-Inhalt') && str_contains($v, 'Seit der Meldung geändert'), 'Zentrale-Ansicht: 18+-Link ohne Ziel und Meldetext, Änderung nach der Meldung sichtbar');

// ---------- Konto: Export und Löschung ----------
$x = me_export($U($anna));
t(count($x['kurzlinks'] ?? []) >= 3 && isset($x['kurzlinks'][0]['ziel']), 'Datenexport enthält die Kurzlinks');
$annaCodes = array_column(gl_list($anna), 'code');
konto_loeschen($U($anna));
t((int)$one('SELECT COUNT(*) FROM gl_links WHERE user_id = ?', [$anna]) === 0 && (int)$one('SELECT COUNT(*) FROM gl_quota WHERE user_id = ?', [$anna]) === 0 && !gl_code_free($annaCodes[0]), 'Kontolöschung entfernt Links, Kürzel bleiben gesperrt');

foreach (glob($tmp . '/srv.log') as $f) if (preg_match('/PHP (Warning|Fatal|Deprecated|Notice)[^\n]*/', (string)file_get_contents($f), $m)) t(false, 'Server-Protokoll: ' . $m[0]);
echo "\n" . ($n - $fails) . " ok, $fails Fehler ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
ob_end_flush();
exit($fails ? 1 : 0);
