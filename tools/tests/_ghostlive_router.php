<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test-Server für GhostLive (nur Tests, Bildschirmfotos): php -S 127.0.0.1:PORT tools/tests/_ghostlive_router.php mit GNL_TMP=<Wegwerf-Ordner>.
 * Owncast ist eine Attrappe: gesendet wird, solange <tmp>/online existiert. Anmelden: /__login?uid=N (mit 2FA-Beweis).
 */
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$tmp = (string)getenv('GNL_TMP');
if ($tmp === '' || !is_dir($tmp . '/data')) { http_response_code(500); exit('GNL_TMP fehlt'); }
$root = realpath(__DIR__ . '/../..');
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && $path !== '/__login' && !str_ends_with($path, '.php') && is_file($root . $path)) return false;
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$GLOBALS['__db_cfg'] = is_file($tmp . '/db.json') ? json_decode((string)file_get_contents($tmp . '/db.json'), true) : null;
if ($GLOBALS['__db_cfg'] === null) unset($GLOBALS['__db_cfg']);
$GLOBALS['__glive_http'] = function (string $method, string $url, array $headers, string $body) use ($tmp): array {
    file_put_contents($tmp . '/http.log', $method . ' ' . $url . ' ' . $body . "\n", FILE_APPEND);
    if (str_ends_with($url, '/api/status')) return [200, json_encode(['online' => is_file($tmp . '/online')])];
    return [200, '{}'];
};
chdir($root);
require_once $root . '/inc/core/pages.php';
if ($path === '/__login') {
    require_once __DIR__ . '/_2fa.php';
    auth_session();
    test_2fa_login((int)($_GET['uid'] ?? 0));
    echo 'ok';
    exit;
}
$file = basename($path === '/' ? 'index.php' : $path);
$_SERVER['SCRIPT_NAME'] = '/' . $file;
$_SERVER['SCRIPT_FILENAME'] = $root . '/' . $file;
require $root . '/' . $file;
