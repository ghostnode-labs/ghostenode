<?php
/**
 * Tests für die Datenschutzerklärung (datenschutz.php, inc/modules/privacy.php, Admin → System → Datenschutz) – nur Testdaten.
 *   php tools/tests/privacy_test.php                (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/privacy_test.php         (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Geprüft: leere Angaben → sichtbarer Hinweis „Angaben zum Verantwortlichen werden ergänzt“ und keine E-Mail-Adresse aus Code/Git,
 * Speichern/Prüfen der Felder (Kontakt nur E-Mail oder https), Ausgabe maskiert, Rechte (ohne system.manage 403), Seitenregister,
 * Links auf Startseite/Downloads, SignPath-Hinweis. NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpriv-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/privacy.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
foreach (array_merge(array_keys(PRIVACY_KEYS), ['privacy_updated']) as $k) set_setting($k, '');   // MySQL-Testdatenbank bleibt zwischen Läufen bestehen

// ---------- Modul ----------
$s = privacy_settings();
t(!privacy_controller_complete($s) && $s['privacy_contact'] === '', 'leer: nicht vollständig, kein Kontakt (' . $engine . ')');
t(privacy_contact_valid('') && privacy_contact_valid('privacy@example.org') && privacy_contact_valid('https://example.org/kontakt'), 'Kontakt: leer, E-Mail und https erlaubt');
t(!privacy_contact_valid('http://example.org') && !privacy_contact_valid('javascript:alert(1)') && !privacy_contact_valid('kein kontakt'), 'Kontakt: http, javascript: und freier Text abgelehnt');
t(throws(fn() => privacy_save(['privacy_contact' => 'javascript:alert(1)']), '/E-Mail-Adresse oder eine https-Adresse/') && setting('privacy_contact', '') === '', 'ungültiger Kontakt: nichts gespeichert');
$saved = privacy_save(['privacy_controller_name' => "  Test GmbH\n", 'privacy_controller_address' => "Teststraße 1\r\n\r\n\r\n\r\n12345 Musterstadt\x07", 'privacy_contact' => 'privacy@example.org',
    'privacy_hoster' => '<b>Hoster</b>', 'privacy_authority' => str_repeat('x', 900), 'fremd' => 'nicht speichern']);
t($saved['privacy_controller_name'] === 'Test GmbH' && $saved['privacy_controller_address'] === "Teststraße 1\n\n12345 Musterstadt", 'Speichern: getrimmt, Zeilen normalisiert, Steuerzeichen entfernt');
t(mb_strlen(setting('privacy_authority', '')) === 300 && setting('fremd', '') === '' && setting('privacy_updated', '') === date('Y-m-d'), 'Speichern: Längen begrenzt, nur bekannte Schlüssel, Stand gesetzt');
t(privacy_controller_complete(privacy_settings()), 'vollständig nach dem Speichern');
t(privacy_contact_html('privacy@example.org') === '<a href="mailto:privacy@example.org">privacy@example.org</a>' && privacy_contact_html('https://example.org/a?b="c"') === '<a href="https://example.org/a?b=&quot;c&quot;" rel="noopener">https://example.org/a?b=&quot;c&quot;</a>', 'Kontakt-Link maskiert');

// ---------- Quelltext: keine fest eingetragene E-Mail, Seite registriert ----------
$src = file_get_contents($root . '/datenschutz.php') . file_get_contents($root . '/inc/modules/privacy.php');
preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $src, $m);
t(!$m[0], 'keine E-Mail-Adresse im Code der Seite ' . json_encode($m[0]));
t(isset(PAGE_DEFAULTS['datenschutz.php']) && PAGE_DEFAULTS['datenschutz.php'][4] === 'public' && !in_array('datenschutz.php', PAGE_IGNORE, true), 'Seitenregister: öffentlich, erscheint unter „Mehr“');
pages_sync();
$pg = page_get('datenschutz.php');
t($pg && $pg['title'] === 'Datenschutz' && page_visible_in_index($pg, false), 'Seitenregister: nach pages_sync für Gäste sichtbar');
$idx = file_get_contents($root . '/index.php'); $dl = file_get_contents($root . '/downloads.php');
$sign = 'Free code signing provided by <a href="https://about.signpath.io/" target="_blank" rel="noopener">SignPath.io</a>, certificate by <a href="https://signpath.org/" target="_blank" rel="noopener">SignPath Foundation</a>';
t(str_contains($idx, 'href="datenschutz.php"') && str_contains($dl, 'href="datenschutz.php"'), 'Links: Startseite und Downloads');
t(str_contains($idx, $sign) && str_contains($dl, $sign) && str_contains($idx, 'CODE_SIGNING_POLICY.md') && str_contains($dl, 'CODE_SIGNING_POLICY.md'), 'SignPath-Hinweis + Richtlinie auf Startseite und Downloads');
$admin = file_get_contents($root . '/admin.php');
t((bool)preg_match("/'privacy_save' => 'system\\.manage'/", $admin), 'Admin: Aktion privacy_save braucht system.manage');

// ---------- HTTP (eingebauter PHP-Server, gleiche Datenbank) ----------
foreach (array_merge(array_keys(PRIVACY_KEYS), ['privacy_updated']) as $k) set_setting($k, '');
$sdb = site_db();
$mkrole = function (array $perms) use ($sdb) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PrivT' . bin2hex(random_bytes(3))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UA = ['sys' => auth_create('sys' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'system.manage']), 'Sys'), 'adm' => auth_create('adm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access']), 'Adm')];
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/datenschutz.php") === 0) { $_SERVER["SCRIPT_NAME"] = "/datenschutz.php"; require "datenschutz.php"; exit; } require "admin.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($UA, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $UA[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
/** Einstellung frisch aus der Datenbank (der Server-Prozess hat sie geändert) */
function fs(string $k): string { $c = &setting_cache(); $c = null; return setting($k, ''); }
$form = ['tab' => 'system', 'action' => 'privacy_save', 'privacy_controller_name' => 'Test <i>GmbH</i>', 'privacy_controller_address' => "Teststraße 1\n12345 Musterstadt", 'privacy_contact' => 'https://example.org/kontakt', 'privacy_hoster' => '', 'privacy_authority' => ''];
try {
    $r = req('/datenschutz.php');
    t($r['code'] === 200 && str_contains($r['body'], 'Angaben zum Verantwortlichen werden ergänzt') && !preg_match('/mailto:/', $r['body']), 'Seite leer: 200, sichtbarer Hinweis, kein mailto');
    t(str_contains($r['body'], '14 Tage') && str_contains($r['body'], 'AES-256-GCM') && str_contains($r['body'], 'Art. 77') && str_contains($r['body'], 'id="english"'), 'Seite: Sicherungen, Verschlüsselung, Beschwerderecht, englische Zusammenfassung');
    t(substr_count($r['body'], 'class="ds-card sz-') >= 10 && !str_contains($r['body'], 'max-width:980px'), 'Seite: Karten im 4er-Raster (sz-*)');
    $r = req('/admin.php', '', $form, $same);
    t(fs('privacy_controller_name', '') === '', 'ohne Anmeldung: nichts gespeichert');
    $ja = $login('adm');
    $r = req('/admin.php', $ja, $form, $same);
    t($r['code'] === 403 && fs('privacy_controller_name', '') === '', 'ohne system.manage: 403, nichts gespeichert');
    $js = $login('sys');
    $r = req('/admin.php', $js, $form, ['Origin: https://boese.example']);
    t($r['code'] === 403 && fs('privacy_controller_name', '') === '', 'fremde Herkunft: 403');
    $r = req('/admin.php', $js, $form, $same);
    t($r['code'] === 302 && fs('privacy_controller_name', '') === 'Test <i>GmbH</i>', 'mit system.manage: gespeichert');
    $r = req('/admin.php?tab=system&k=einstellungen', $js);
    t(str_contains($r['body'], 'name="privacy_controller_address"') && str_contains($r['body'], 'Test &lt;i&gt;GmbH&lt;/i&gt;'), 'Admin → System: Formular mit gespeicherten Werten (maskiert)');
    $r = req('/datenschutz.php');
    t(!str_contains($r['body'], 'Angaben zum Verantwortlichen werden ergänzt') && str_contains($r['body'], 'Test &lt;i&gt;GmbH&lt;/i&gt;') && str_contains($r['body'], 'Teststraße 1<br>') && str_contains($r['body'], 'href="https://example.org/kontakt"'), 'Seite gefüllt: Name maskiert, Anschrift mehrzeilig, Kontakt-Link');
    $r = req('/admin.php', $js, ['privacy_contact' => 'nope'] + $form, $same);
    t($r['code'] === 302 && str_contains(urldecode($r['head']), 'https-Adresse') && fs('privacy_contact', '') === 'https://example.org/kontakt', 'ungültiger Kontakt im Admin: Fehlermeldung, alter Wert bleibt');
} finally {
    proc_terminate($proc);
    foreach (array_merge(array_keys(PRIVACY_KEYS), ['privacy_updated']) as $k) set_setting($k, '');
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
