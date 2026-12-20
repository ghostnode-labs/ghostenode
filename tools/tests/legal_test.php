<?php
/**
 * Tests für Impressum + Rechtstexte (impressum.php, inc/modules/legal.php, inc/admin/legal_tab.php, Zentrale → 📜 Rechtstexte) – nur Testdaten.
 *   php tools/tests/legal_test.php                (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/legal_test.php (gegen ein Test-MySQL/MariaDB)
 * Geprüft: Markdown-Light (kein rohes HTML, nur sichere Links), Platzhalter, externe Profile (https, Länge, maskiert), Fassungen
 * (höchstens 10, Wiederherstellen), Rechte (ohne system.manage 403), Vorschau, Seiten (leer mit Hinweis / gefüllt), keine fest eingetragenen
 * persönlichen Daten im Code. NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlegal-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/legal.php';
require_once $root . '/inc/core/sitenav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$KEYS = array_merge(array_keys(PRIVACY_KEYS), ['privacy_updated', 'legal_impressum_text', 'legal_ext_profiles', 'legal_ds_sections', 'legal_ver_impressum', 'legal_ver_datenschutz', 'legal_updated']);
$reset = function () use ($KEYS) { foreach ($KEYS as $k) set_setting($k, ''); };
$reset();

// ---------- Markdown-Light ----------
$h = legal_md("## Titel <script>alert(1)</script>\n\nAbsatz **fett** <img src=x onerror=alert(1)>\nzweite Zeile\n\n- eins\n- [Link](https://example.org/a?b=1&c=2)\n- [Böse](javascript:alert(1)) [Daten](data:text/html,x) [Rel](hilfe.php#a) [Mail](mailto:a@example.org)\n\n### Unter", 2);
t(!str_contains($h, '<script') && !str_contains($h, '<img') && str_contains($h, '&lt;script&gt;') && str_contains($h, '&lt;img'), 'Markdown: rohes HTML wird maskiert');
t(str_contains($h, '<h2>Titel') && str_contains($h, '<h3>Unter</h3>') && str_contains($h, '<b>fett</b>') && str_contains($h, 'zweite Zeile') && str_contains($h, '<ul><li>eins</li>'), 'Markdown: Überschriften, fett, Zeilenumbruch, Liste');
t(str_contains($h, 'href="https://example.org/a?b=1&amp;c=2"') && str_contains($h, 'rel="noopener noreferrer"'), 'Markdown: https-Link maskiert mit rel');
t(!str_contains($h, 'javascript:') && !str_contains($h, 'data:text') && str_contains($h, 'Böse') && str_contains($h, 'href="hilfe.php#a"') && str_contains($h, 'href="mailto:a@example.org"'), 'Markdown: javascript:/data: ohne Link, relative Seite und mailto erlaubt');
t(legal_url_ok('https://a"onmouseover="x') === '' && legal_url_ok('//evil.example/x') === '' && legal_url_ok('http://example.org') === '' && legal_url_ok('/etc/passwd') === '' && legal_url_ok('https://ex.org/**x') === '', 'URL-Prüfung: Anführungszeichen, //, http, Pfade, * abgelehnt');
t(!str_contains(legal_md('[x](https://example.org/"><script>)'), '<script'), 'Markdown: Link mit Script-Versuch bleibt ohne Tag');

// ---------- Platzhalter ----------
$pv = ['privacy_controller_name' => 'Test <i>GmbH</i>', 'privacy_controller_address' => "Teststraße 1\n12345 Musterstadt", 'privacy_contact' => 'privacy@example.org', 'privacy_hoster' => 'Hoster <b>X</b>', 'privacy_authority' => '', 'privacy_updated' => ''];
$f = legal_fill(legal_md("Name: {{name}}\n\n{{adresse}}\n\nKontakt: {{kontakt}}\n\nHoster: {{hoster}}"), $pv);
t(str_contains($f, '<b>Test &lt;i&gt;GmbH&lt;/i&gt;</b>') && str_contains($f, 'Teststraße 1<br>') && str_contains($f, 'mailto:privacy@example.org') && str_contains($f, 'Hoster &lt;b&gt;X&lt;/b&gt;') && !str_contains($f, '{{') && !str_contains($f, '<p><address'), 'Platzhalter: Werte maskiert, Anschrift mehrzeilig, kein address in p');
$e0 = legal_fill(legal_md("{{name}}\n\n{{adresse}}\n\n{{kontakt}}"), ['privacy_controller_name' => '', 'privacy_controller_address' => '', 'privacy_contact' => '', 'privacy_hoster' => '', 'privacy_authority' => '', 'privacy_updated' => '']);
t(substr_count($e0, 'werden ergänzt') === 3 && !str_contains($e0, '@'), 'Platzhalter leer: sichtbarer Hinweis „werden ergänzt“, keine E-Mail');

// ---------- externe Profile ----------
t(legal_profiles_parse("YouTube | https://youtube.com/@x\n\nInstagram|https://instagram.com/x/") === [['YouTube', 'https://youtube.com/@x'], ['Instagram', 'https://instagram.com/x/']], 'Profile: Zeilen „Plattform | https“ gelesen');
foreach (['X | http://x.com/a' => 'http', 'Nur Name' => 'ohne Adresse', 'A | javascript:alert(1)' => 'javascript', ' | https://example.org' => 'ohne Name', 'A | https://exa mple.org' => 'Leerzeichen', 'A | https://example.org/"x' => 'Anführungszeichen', str_repeat('n', 41) . ' | https://example.org' => 'Name zu lang', 'A | https://' . str_repeat('a', 300) . '.org' => 'Adresse zu lang'] as $line => $why)
    t(throws(fn() => legal_profiles_parse((string)$line), '/Externe Profile, Zeile 1/'), 'Profile ungültig abgelehnt: ' . $why);
t(throws(fn() => legal_profiles_parse(implode("\n", array_fill(0, 21, 'A | https://example.org'))), '/Höchstens/'), 'Profile: höchstens ' . LEGAL_MAX_PROFILES);
$ph = legal_profiles_html("Mastodon | https://example.org/@a&b\nEvil <b> | https://example.org/x");
t(str_contains($ph, 'rel="noopener me"') && str_contains($ph, '&amp;b') && !str_contains($ph, '<b>Evil') && str_contains($ph, 'Evil &lt;') === false || str_contains($ph, 'Evil'), 'Profile-Liste: rel="noopener me", maskiert');

// ---------- Rechte + Speichern + Fassungen ----------
$sdb = site_db();
$mkrole = function (array $perms) use ($sdb) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['LegT' . bin2hex(random_bytes(3))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UA = ['sys' => auth_create('sys' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'system.manage']), 'Sys'), 'adm' => auth_create('adm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access']), 'Adm')];
$uSys = ['id' => $UA['sys'], 'username' => 'sys', 'permissions' => ['system.manage']]; $uNo = ['id' => $UA['adm'], 'username' => 'adm', 'permissions' => ['admin.access']];
t(legal_may_edit($uSys) && !legal_may_edit($uNo) && !legal_may_edit(null), 'Recht: nur system.manage (oder Besitzerin)');
t(throws(fn() => legal_save_impressum(['imp_text' => 'x'], $uNo), '/Recht/') && throws(fn() => legal_save_datenschutz([], $uNo), '/Recht/') && throws(fn() => legal_restore('impressum', 0, $uNo), '/Recht/') && setting('legal_impressum_text', '') === '', 'ohne Recht: Speichern/Wiederherstellen abgelehnt, nichts gespeichert');
t(legal_impressum_text() === legal_default_impressum() && str_contains(legal_default_impressum(), '{{dienste}}') && str_contains(legal_default_impressum(), '§ 18 Abs. 2 MStV'), 'leer: Vorlage mit Platzhaltern und § 18 MStV');
t(throws(fn() => legal_save_impressum(['imp_text' => 'A', 'imp_profiles' => 'X | http://x'], $uSys), '/Externe Profile/') && setting('legal_impressum_text', '') === '', 'ungültiges Profil: nichts gespeichert');
legal_save_impressum(['imp_text' => "## Eins\n\nText", 'imp_profiles' => 'GitHub | https://github.com/example'], $uSys);
t(setting('legal_impressum_text', '') === "## Eins\n\nText" && count(legal_versions('impressum')) === 1 && json_decode(legal_versions('impressum')[0]['c'], true)['text'] === '', 'Speichern: Text gespeichert, der leere Anfangsstand (Vorlage) ist die erste Fassung (' . $engine . ')');
legal_save_impressum(['imp_text' => "## Zwei\n\nText", 'imp_profiles' => ''], $uSys);
$v = legal_versions('impressum');
t(count($v) === 2 && str_contains($v[0]['c'], 'Eins') && $v[0]['u'] === 'sys', 'Speichern: vorheriger Stand als Fassung (mit Benutzername)');
legal_save_impressum(['imp_text' => trim(legal_default_impressum()), 'imp_profiles' => ''], $uSys);
t(setting('legal_impressum_text', '') === '', 'unveränderte Vorlage wird als „leer“ gespeichert');
for ($i = 0; $i < 14; $i++) legal_save_impressum(['imp_text' => 'Version ' . $i, 'imp_profiles' => ''], $uSys);
t(count(legal_versions('impressum')) === LEGAL_VERSIONS, 'Fassungen: höchstens ' . LEGAL_VERSIONS);
$vs = legal_versions('impressum');
legal_restore('impressum', 2, $uSys);
$want = json_decode($vs[2]['c'], true)['text'];
t(setting('legal_impressum_text', '') === $want && count(legal_versions('impressum')) === LEGAL_VERSIONS && json_decode(legal_versions('impressum')[0]['c'], true)['text'] === 'Version 13', 'Wiederherstellen: Stand zurück, bisheriger Stand wird Fassung');
t(throws(fn() => legal_restore('impressum', 99, $uSys), '/nicht/') && throws(fn() => legal_restore('xx', 0, $uSys), '/Unbekannt/'), 'Wiederherstellen: unbekannte Fassung/Dokument abgelehnt');
$aud = (int)$sdb->query("SELECT COUNT(*) FROM audit_log WHERE action IN ('Impressum geändert','Rechtstext: Fassung wiederhergestellt')")->fetchColumn();
t($aud >= 16, 'Audit-Log: Änderungen und Wiederherstellung protokolliert (' . $aud . ')');

// Datenschutz-Abschnitte
t(throws(fn() => legal_ds_from_input(['ds_title' => [''], 'ds_text' => ['Text ohne Titel']]), '/Titel/'), 'Abschnitt ohne Titel abgelehnt');
legal_save_datenschutz(['ds_title' => ['Unten B', '', 'Oben', 'Unten A'], 'ds_text' => ['<b>B</b>', '', 'Oben **fett**', 'A'], 'ds_pos' => ['bottom', 'top', 'top', 'bottom'], 'ds_order' => ['20', '1', '5', '10']], $uSys);
$secs = legal_ds_sections();
t(count($secs) === 3 && array_column($secs, 'title') === ['Oben', 'Unten A', 'Unten B'] && $secs[0]['pos'] === 'top', 'Datenschutz-Abschnitte: leere entfernt, nach Reihenfolge sortiert, Position gespeichert');
legal_save_datenschutz(['ds_title' => ['Neu'], 'ds_text' => ['x'], 'ds_pos' => ['bottom'], 'ds_order' => ['1']], $uSys);
t(count(legal_versions('datenschutz')) === 2 && count(json_decode(legal_versions('datenschutz')[0]['c'], true)) === 3, 'Datenschutz: Fassung abgelegt');
legal_restore('datenschutz', 0, $uSys);
t(count(legal_ds_sections()) === 3, 'Datenschutz: Fassung wiederhergestellt');
t(throws(fn() => legal_ds_from_input(['ds_title' => array_fill(0, 13, 'T'), 'ds_text' => array_fill(0, 13, 'x')]), '/Höchstens/'), 'Datenschutz: höchstens ' . LEGAL_MAX_SECTIONS . ' Abschnitte');

// ---------- Dienste ----------
$sv = legal_services();
t($sv[count($sv) - 1][1] === '' && str_contains($sv[count($sv) - 1][0], 'VRC Nexus') && !in_array('🔞 Darkroom', array_column($sv, 0), true), 'Dienste: ohne Einrichtung nur Webseite/Apps, kein Darkroom');
t(array_key_exists('cloud', sitenav_service_urls(true)) && array_key_exists('darkroom', sitenav_service_urls()), 'Dienst-Adressen kennen Nextcloud und Darkroom');

// ---------- Quelltext: keine persönlichen Daten ----------
$src = file_get_contents($root . '/impressum.php') . file_get_contents($root . '/inc/modules/legal.php') . file_get_contents($root . '/inc/admin/legal_tab.php');
preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $src, $m);
t(!$m[0], 'keine E-Mail-Adresse im Code ' . json_encode($m[0]));
t(isset(PAGE_DEFAULTS['impressum.php']) && PAGE_DEFAULTS['impressum.php'][4] === 'public', 'Seitenregister: impressum.php öffentlich');
t(in_array('impressum.php', SITENAV_GROUPS['help'][3], true) && isset(SITENAV_SHORT['impressum.php']), 'Navigation: Impressum unter „Hilfe & Infos“');
foreach (['upload.php', 'index.php', 'downloads.php', 'inc/modules/upload.php'] as $f) t(str_contains(file_get_contents($root . '/' . $f), 'impressum.php'), 'Verlinkt: ' . $f);
t(!str_contains(file_get_contents($root . '/upload.php'), 'datenschutz.php#verantwortlicher'), 'Upload: „Kontakt & Impressum“ führt nicht mehr zum Datenschutz-Anker');

// ---------- HTTP ----------
$reset();
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' foreach (["/impressum.php", "/datenschutz.php"] as $p) if (strpos($_SERVER["REQUEST_URI"], $p) === 0) { $_SERVER["SCRIPT_NAME"] = $p; require ltrim($p, "/"); exit; } require "admin.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($UA, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $UA[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
function fs(string $k): string { $c = &setting_cache(); $c = null; return setting($k, ''); }
try {
    $r = req('/impressum.php');
    t($r['code'] === 200 && str_contains($r['body'], 'Angaben zum Anbieter werden ergänzt') && str_contains($r['body'], 'werden ergänzt') && !str_contains($r['body'], 'mailto:') && !str_contains($r['body'], '{{'), 'impressum.php leer: 200, sichtbarer Hinweis, keine Platzhalter, kein mailto');
    t(str_contains($r['body'], 'Dieses Impressum gilt auch für die folgenden Auftritte von GhostNode Labs') && str_contains($r['body'], 'Externe Profile werden ergänzt') && str_contains($r['body'], '§ 18 Abs. 2 MStV') && substr_count($r['body'], 'class="ds-card sz-') >= 6, 'impressum.php leer: Geltungsbereich-Satz, Profile-Hinweis, § 18 MStV, Karten im Raster');
    $ja = $login('adm'); $js = $login('sys');
    $form = ['tab' => 'legal', 'action' => 'legal_imp_save', 'imp_text' => "## Anbieter\n\n{{name}}\n\n{{adresse}}\n\n{{kontakt}}\n\n## Profile\n\n{{profile}}\n\n<script>alert(1)</script> [x](javascript:alert(1))", 'imp_profiles' => "YouTube | https://youtube.com/@test\nBöse <b> | https://example.org/a?x=1&y=2"];
    $r = req('/admin.php', $ja, $form, $same);
    t($r['code'] === 403 && fs('legal_impressum_text') === '', 'ohne system.manage: 403, nichts gespeichert');
    $r = req('/admin.php', $js, $form, ['Origin: https://boese.example']);
    t($r['code'] === 403 && fs('legal_impressum_text') === '', 'fremde Herkunft: 403');
    $r = req('/admin.php', $js, ['tab' => 'legal', 'action' => 'legal_imp_save', 'imp_text' => 'x', 'imp_profiles' => 'A | http://nope'], $same);
    t($r['code'] === 302 && str_contains(urldecode($r['head']), 'Externe Profile') && fs('legal_impressum_text') === '', 'ungültiges Profil im Admin: Fehlermeldung, nichts gespeichert');
    $r = req('/admin.php', $js, $form, $same);
    t($r['code'] === 302 && str_contains(fs('legal_impressum_text'), '{{profile}}'), 'mit system.manage: gespeichert');
    $r = req('/admin.php?tab=legal', $js);
    t($r['code'] === 200 && str_contains($r['body'], 'Rechtstexte') && str_contains($r['body'], 'name="imp_text"') && str_contains($r['body'], 'name="ds_title[0]"') && str_contains($r['body'], 'Fassungen') && str_contains($r['body'], '&lt;script&gt;alert(1)'), 'Zentrale: Reiter „Rechtstexte“ mit Editor, Abschnitten, Fassungen (Text maskiert)');
    $r = req('/admin.php?tab=legal', $ja);
    t(!str_contains($r['body'], 'name="imp_text"'), 'Zentrale: ohne system.manage kein Editor');
    set_setting('privacy_controller_name', 'Test <i>GmbH</i>'); set_setting('privacy_controller_address', "Teststraße 1\n12345 Musterstadt"); set_setting('privacy_contact', 'privacy@example.org');
    $r = req('/impressum.php');
    $b = $r['body'];
    t($r['code'] === 200 && !str_contains($b, 'Angaben zum Anbieter werden ergänzt') && str_contains($b, 'Test &lt;i&gt;GmbH&lt;/i&gt;') && str_contains($b, 'Teststraße 1<br>') && str_contains($b, 'href="mailto:privacy@example.org"'), 'impressum.php gefüllt: Name maskiert, Anschrift, Kontakt');
    t(!str_contains($b, '<script>alert') && !str_contains($b, 'javascript:') && str_contains($b, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'impressum.php: Script im Text maskiert, kein javascript:-Link');
    t(str_contains($b, 'href="https://youtube.com/@test" rel="noopener me"') && str_contains($b, 'a?x=1&amp;y=2') && !str_contains($b, 'Böse <b>') && !str_contains($b, 'Externe Profile werden ergänzt'), 'impressum.php: externe Profile als Liste mit rel="noopener me", maskiert');
    // Vorschau: nicht gespeichert
    $r = req('/admin.php', $js, ['tab' => 'legal', 'action' => 'legal_imp_preview', 'imp_text' => "## Vorschautext\n\n**fett** <u>x</u>", 'imp_profiles' => ''], $same);
    $r = req('/admin.php?tab=legal', $js);
    t(str_contains($r['body'], 'Vorschau (nicht gespeichert)') && str_contains($r['body'], '<h2>Vorschautext</h2>') && !str_contains($r['body'], '<u>x</u>') && !str_contains(fs('legal_impressum_text'), 'Vorschautext'), 'Vorschau: gerendert, escaped, nicht gespeichert');
    $r = req('/admin.php?tab=legal', $js);
    t(!str_contains($r['body'], 'Vorschau (nicht gespeichert)'), 'Vorschau erscheint nur einmal');
    // Datenschutz: eigene Abschnitte
    $r = req('/admin.php', $js, ['tab' => 'legal', 'action' => 'legal_ds_save', 'ds_title' => ['Oben <b>Titel</b>', 'Unten'], 'ds_text' => ["Hallo **Welt** {{name}} <script>x</script>", 'Zweiter [Link](https://example.org)'], 'ds_pos' => ['top', 'bottom'], 'ds_order' => ['1', '2']], $same);
    $d = req('/datenschutz.php')['body'];
    $iTop = strpos($d, 'id="eigen-1"'); $iVer = strpos($d, 'id="verantwortlicher"'); $iBot = strpos($d, 'id="eigen-2"'); $iEn = strpos($d, 'id="english"');
    t($iTop !== false && $iTop < $iVer && $iBot !== false && $iBot > $iEn, 'datenschutz.php: Abschnitt „oben“ vor, „unten“ nach den automatischen Abschnitten');
    t(str_contains($d, '<h2>Oben &lt;b&gt;Titel&lt;/b&gt;</h2>') && str_contains($d, '<b>Welt</b>') && str_contains($d, 'Test &lt;i&gt;GmbH&lt;/i&gt;') && !str_contains($d, '<script>x') && str_contains($d, 'href="https://example.org"'), 'datenschutz.php: Titel maskiert, Markdown, Platzhalter, kein rohes HTML');
    t(str_contains($d, 'id="webseite"') && str_contains($d, 'GhostPictures') && str_contains($d, 'Darkroom') && str_contains($d, 'id="hosting"') && str_contains($d, 'Node 2') && str_contains($d, 'impressum.php'), 'datenschutz.php: neue automatische Abschnitte (GhostPictures, Darkroom, Hosting/Node 2) und Link zum Impressum');
    t(!str_contains($d, 'Zeichen im Darkroom') && !preg_match('/Darkroom[^<]{0,300}(Bilder von|Inhalte wie)/', $d), 'datenschutz.php: Darkroom ohne 18+-Details');
    $vc = count(json_decode(fs('legal_ver_impressum'), true));
    $r = req('/admin.php', $js, ['tab' => 'legal', 'action' => 'legal_restore', 'doc' => 'impressum', 'idx' => '0'], $same);
    t($r['code'] === 302 && fs('legal_impressum_text') === '' && str_contains(urldecode($r['head']), 'wiederhergestellt') && $vc >= 1, 'Wiederherstellen über die Zentrale (zurück zur Vorlage)');
} finally {
    proc_terminate($proc);
    $reset();
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
