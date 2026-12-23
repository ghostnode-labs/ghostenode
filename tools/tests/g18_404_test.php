<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * g18.php ohne das Recht: „nicht gefunden“ (404) ohne Hinweis; ungeprüfte Konten sehen ohne weitere Sperre die Seite „403 · 18+“ – unabhängig davon, welche Sperre gerade sonst greift
 * (Not-Aus, Wartung, „Nur Team“). Mit dem Recht bleibt der Not-Aus genauso wirksam wie vorher. Echte Aufrufe, ohne Netz.
 *   php tools/tests/g18_404_test.php   (SQLite in einem Wegwerf-Ordner)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gng404-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/index.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/ghost18.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }

$db = site_db(); pages_sync();
$mkRole = static function (string $name, array $perms) use ($db): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$ohne = auth_create('ohnerecht', 'Test-Passwort-123!', $mkRole('OhneRecht', []), 'Ohne Recht');
$mit = auth_create('mitrecht', 'Test-Passwort-123!', $mkRole('MitRecht', [G18_PERM]), 'Mit Recht');

$router = $tmp . '/router.php';
$dbCfg = isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '';   // auf MySQL dieselbe Datenbank wie der Test
file_put_contents($router, '<?php ' . $dbCfg . 'define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); chdir(' . var_export($root, true) . ');
$f = ltrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/");
if ($f === "__login") { require ' . var_export("$root/inc/core/pages.php", true) . '; require ' . var_export("$root/tools/tests/_2fa.php", true) . '; auth_session(); test_2fa_login((int)$_GET["u"]); echo "ok"; exit; }
if (!preg_match("/^[A-Za-z0-9_-]+\.php$/", $f) || !is_file($f)) return false;
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), array_fill_keys(['http_proxy', 'https_proxy', 'HTTPS_PROXY', 'ALL_PROXY'], 'http://127.0.0.1:9'), ['no_proxy' => '127.0.0.1,localhost']);
$proc = proc_open([PHP_BINARY, '-d', 'allow_url_fopen=0', '-S', '127.0.0.1:' . $port, '-t', $root, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
register_shutdown_function(static function () use (&$proc) { if (is_resource($proc)) proc_terminate($proc); });
$get = static function (string $path, string $jar, ?array $post = null) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . '/' . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 Firefox/140.0', 'Accept-Language: de']]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); unset($ch);
    return [$code, $body];
};
$jarO = "$tmp/o.jar"; $jarM = "$tmp/m.jar";
$get('__login?u=' . $ohne, $jarO); $get('__login?u=' . $mit, $jarM);

foreach (['ohne Sperre' => [], 'Not-Aus' => ['discord_nsfw_off' => '1'], '„Nur Team“' => ['adult_stage' => '1'], 'Wartung' => ['maintenance' => '1']] as $was => $set) {
    foreach (['discord_nsfw_off' => '', 'adult_stage' => '', 'maintenance' => '0'] as $k => $v) set_setting($k, $set[$k] ?? $v);
    [$code, $html] = $get('g18.php', $jarO);
    $leise = !preg_match('/18\+|🔞|g18-|Not-Aus|Verified/u', strip_tags($html));
    // Wartung sperrt die ganze Webseite schon vorher (eigene Seite) – dann zählt nur, dass nichts verraten wird
    // ohne Altersprüfung und ohne weitere Sperre: feste Seite „403 · 18+“ (Besitzerin 2026-12-23) – ohne Namen, Inhalt oder Grund
    if ($was === 'ohne Sperre') t($code === 403 && str_contains($html, 'Ab hier 18+') && !preg_match('/Ghost18|g18-|Not-Aus|Team|Recht/u', strip_tags($html)), 'ungeprüft, ohne Sperre: nur die Seite „403 · 18+“');
    else t(($code === 404 || ($was === 'Wartung' && $code === 503)) && $leise, "ohne Recht, $was: $code ohne Hinweis");
    [$code, $html] = $get('g18.php', $jarM);
    t($code !== 404, "mit Recht, $was: nicht versteckt ($code)");
    if ($was === '„Nur Team“') t($code === 403 && (str_contains($html, g18_reason_text('team')) || str_contains($html, e(g18_reason_text('team')))), 'mit Recht: „Nur Team“ sagt es wie bisher');
    if ($was === 'Not-Aus') t(str_contains($html, g18_reason_text('panik')) || str_contains($html, e(g18_reason_text('panik'))), 'mit Recht: Not-Aus sperrt wie bisher');
}
proc_terminate($proc);
echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
