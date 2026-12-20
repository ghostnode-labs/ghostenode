<?php
/**
 * Gemeinsame Testhilfe für stats94_test.php, help94_test.php und roadvote94_test.php (nur Testdaten, Wegwerf-Ordner, eigener PHP-Server auf 127.0.0.1).
 * Datenbank: SQLite im Wegwerf-Ordner oder – mit $GLOBALS['__db_cfg'] vorher gesetzt (tools/tests/README.md) – MySQL/MariaDB.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnw94b-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data/cache', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once __DIR__ . '/_csrf.php';
acc_schema();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n, $r; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) { $fails++; if (getenv('DEBUG') && is_array($r ?? null) && isset($r['head'])) echo '   → ' . substr(str_replace("\n", ' ', $r['head'] . substr(strip_tags($r['body']), 0, 400)), 0, 700) . "\n"; } }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function q1(string $sql, array $a = []) { $st = site_db()->prepare($sql); $st->execute($a); $v = $st->fetchColumn(); $st->closeCursor(); return $v; }
function rl_reset(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
$mkrole = function (array $perms) use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['W94B' . $tag . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$mkuser = fn(string $k, int $role) => auth_create($k . $tag, 'Test-Passwort-123!', $role, ucfirst($k) . ' ' . $tag);

/** PHP-Server starten (nur die genannten Seiten); setzt $port, $proc. */
function w94b_server(array $pages): void {
    global $tmp, $cfg, $root, $port, $proc;
    file_put_contents($tmp . '/cfg.json', json_encode($cfg));
    $router = $tmp . '/router.php';
    file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
        . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
        . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
        . ' $f = ltrim($u, "/"); if (preg_match("#^assets/[A-Za-z0-9_./-]+\\.(css|js|svg|png|woff2?)$#", $f) && is_file($f) && strpos($f, "..") === false) return false;'
        . ' if (!in_array($f, ' . var_export($pages, true) . ', true)) { http_response_code(404); exit; }'
        . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
    $sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
    $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, $root, ['PHP_CLI_SERVER_WORKERS' => '3']);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
}
function req(string $path, string $jar = '', ?array $post = null, array $hdr = [], bool $multipart = false): array {
    global $port;
    if ($post !== null) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $multipart ? $post : http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
function w94b_login(int $uid): string { global $tmp; $jar = $tmp . '/jar_' . $uid; req('/__testlogin/' . $uid, $jar); return $jar; }
function w94b_done(): void {
    global $proc, $tmp, $fails, $n;
    if (!empty($proc)) proc_terminate($proc);
    if (getenv('KEEP_TMP')) echo "tmp: $tmp\n"; else rmrf($tmp);
    echo "\n" . ($n - $fails) . "/$n ok\n";
    exit($fails ? 1 : 0);
}
