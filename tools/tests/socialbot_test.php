<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.8: Tests für socialbot.php (Hülle des Social-Bot-Dashboards) und die optionalen Dashboard-Einträge von inc/modules/ext.php.
 * Nur Testdaten: Wegwerf-Datenordner, Platzhalter-Module (GN_EXT_DIR) – kein echtes Modul, kein Netz.
 *   php tools/tests/socialbot_test.php            (SQLite)
 *   php my.php tools/tests/socialbot_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$ROOT = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnsb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/ext/instagram', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
putenv('GN_EXT_DIR=' . $tmp . '/ext');
require $ROOT . '/inc/core/pages.php';
require_once $ROOT . '/inc/modules/ext.php';
register_shutdown_function(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$sfx = bin2hex(random_bytes(3));
$mkrole = function (array $perms) use ($db, $sfx) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['SbT' . $sfx . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$U = ['ig' => auth_create('sbig' . $sfx, 'Test-Passwort-123!', $mkrole(['instagram.manage']), 'Social'), 'none' => auth_create('sbno' . $sfx, 'Test-Passwort-123!', $mkrole([]), 'Ohne')];

// Platzhalter-Module
$mod = $tmp . '/ext/instagram/module.php';
$dashMod = <<<'PHP'
<?php
if (!defined('APP_ROOT')) exit;
function sbt_view($u, $tab) { echo '<div class="grid2"><section class="panel sz-m">DASH-ANSICHT tab=' . htmlspecialchars($tab) . ' user=' . (int)$u['id'] . '</section>'
    . '<form method="post" action="socialbot.php"><input type="hidden" name="tab" value="queue"><input type="hidden" name="action" value="ig_sb_test"><button>x</button></form></div>'; }
function sbt_post($a, $in, $u) { if (($in['x'] ?? '') === 'bad') throw new InvalidArgumentException('Eingabe ungültig'); return 'DASH-AKTION ' . $a . ' ' . ($in['x'] ?? ''); }
function sbt_file($name, $u) { return $name === str_repeat('a', 32) . '.jpg' ? ['mime' => 'image/jpeg', 'bytes' => "\xFF\xD8\xFFtest"] : null; }
ext_register('instagram', ['api' => 1, 'version' => '1.2.0', 'admin_view' => 'sbt_view', 'admin_post' => 'sbt_post', 'actions' => ['ig_a'],
    'dashboard_view' => 'sbt_view', 'dashboard_post' => 'sbt_post', 'dashboard_file' => 'sbt_file', 'dashboard_title' => "Social-Bot\x01",
    'dashboard_actions' => ['ig_sb_test', 'users_delete', 'IG_X', 'ig_' . str_repeat('y', 60)]]);
PHP;
$oldMod = "<?php\nif (!defined('APP_ROOT')) exit;\nfunction o_v(\$u) { echo 'ALT'; }\nfunction o_p(\$a, \$in) { return 'ALT'; }\next_register('instagram', ['api' => 1, 'version' => '1.1.0', 'admin_view' => 'o_v', 'admin_post' => 'o_p', 'actions' => ['ig_a']]);\n";

// ---------- ext.php: Kompatibilität (Unterprozess je Modul, ein geladenes Modul bleibt sonst geladen) ----------
$probe = function (?string $code) use ($tmp, $mod, $ROOT, $cfg) {
    if ($code === null) @unlink($mod); else file_put_contents($mod, $code);
    $s = $tmp . '/probe.php';
    file_put_contents($s, '<?php define("DATA_DIR", ' . var_export($tmp . '/data', true) . '); $c = ' . var_export($cfg, true) . '; if ($c) $GLOBALS["__db_cfg"] = $c; $_SERVER["REMOTE_ADDR"] = "127.0.0.1";'
        . ' require ' . var_export($ROOT . '/inc/core/pages.php', true) . '; require_once ' . var_export($ROOT . '/inc/modules/ext.php', true) . ';'
        . ' echo json_encode(["state" => ext_state("instagram")["state"], "dash" => ext_dashboard("instagram"), "actions" => ext_admin_actions()]);');
    return json_decode((string)shell_exec('GN_EXT_DIR=' . escapeshellarg($tmp . '/ext') . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($s) . ' 2>&1'), true) ?: [];
};
$r = $probe($oldMod);
t(($r['state'] ?? '') === 'ready' && $r['dash'] === null && $r['actions'] === ['ig_a' => 'instagram.manage'], 'API 1 ohne Dashboard-Einträge: lädt wie bisher, kein Dashboard');
$r = $probe($dashMod);
t(($r['state'] ?? '') === 'ready' && ($r['dash']['actions'] ?? null) === ['ig_sb_test' => true] && $r['dash']['perm'] === 'instagram.manage' && $r['dash']['page'] === 'socialbot.php'
  && $r['dash']['title'] === 'Social-Bot' && $r['actions'] === ['ig_a' => 'instagram.manage'], 'API 1 mit Dashboard: nur Aktionen mit Präfix ig_, Recht aus EXT_MODULES, Titel bereinigt, Admin-Aktionen unverändert');
$r = $probe(null);
t(($r['state'] ?? '') === 'missing' && $r['dash'] === null, 'Ohne Modul: kein Dashboard');

// ---------- Menü ----------
t(PAGE_REQUIRED_PERMISSION['socialbot.php'] === 'instagram.manage' && PAGE_REQUIRES_EXT['socialbot.php'] === 'instagram' && isset(PAGE_DEFAULTS['socialbot.php']), 'Seite im Register: Recht instagram.manage, nur mit Modul');
$page = ['slug' => 'socialbot.php', 'kind' => 'file', 'hidden' => 0, 'access' => 'users', 'allowed_roles' => ''];
t(!page_visible_in_index($page, false), 'Gäste/ohne Modul: nicht im Menü');

// ---------- HTTP ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($ROOT, true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__menu") === 0) { require "inc/core/pages.php"; $p = ["slug" => "socialbot.php", "kind" => "file", "hidden" => 0, "access" => "users", "allowed_roles" => ""]; echo page_visible_in_index($p, false) ? "sichtbar" : "versteckt"; exit; }'
    . ' $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if ($p === "/socialbot.php") { require "socialbot.php"; exit; } http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['GN_EXT_DIR' => $tmp . '/ext']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, bool $csrf = true): array {
    global $port;
    require_once __DIR__ . '/_csrf.php';
    $hdr = $csrf ? test_csrf_hdr($jar) : [];
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
try {
    $ji = $login('ig'); $jn = $login('none');
    // ohne Modul
    @unlink($mod);
    $r = req('/socialbot.php');
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next=socialbot.php'), 'Ohne Anmeldung → Anmeldung');
    $r = req('/socialbot.php', $ji);
    t($r['code'] === 404 && !str_contains($r['body'], 'DASH-ANSICHT') && !str_contains($r['body'], 'ghostnode instagram'), 'Ohne Modul: neutrale 404-Seite');
    t(req('/__menu', $ji)['body'] === 'versteckt', 'Ohne Modul: nicht im Menü');
    // mit Modul
    file_put_contents($mod, $dashMod);
    $r = req('/socialbot.php', $jn);
    t($r['code'] === 403 && !str_contains($r['body'], 'DASH-ANSICHT'), 'Ohne Recht instagram.manage → 403');
    t(req('/__menu', $jn)['body'] === 'versteckt' && req('/__menu', $ji)['body'] === 'sichtbar', 'Menü: nur mit Recht und Modul');
    $r = req('/socialbot.php?tab=queue', $ji);
    t($r['code'] === 200 && str_contains($r['body'], 'DASH-ANSICHT tab=queue user=' . $U['ig']) && str_contains($r['body'], 'assets/js/socialbot.js') && str_contains($r['body'], 'data-nxm-c4'), 'Mit Recht + Modul: Seite rendert (Bereich, Skriptdatei, 4-Spalten-Raster)');
    t((bool)preg_match('#<form method="post" action="socialbot.php"><input type="hidden" name="_csrf" value="[A-Za-z0-9_-]{20,}">#', $r['body']), 'CSRF-Token automatisch in jedem POST-Formular');
    t(req('/socialbot.php?tab=../../x', $ji)['code'] === 200 && str_contains(req('/socialbot.php?tab=../../x', $ji)['body'], 'tab=overview'), 'Ungültiger Bereich → Übersicht');
    // Aktionen
    $r = req('/socialbot.php', $ji, ['tab' => 'queue', 'action' => 'ig_sb_test', 'x' => 'eins'], false);
    t($r['code'] === 403 && !str_contains($r['head'], 'DASH-AKTION'), 'POST ohne CSRF-Token → 403');
    $r = req('/socialbot.php', $ji, ['tab' => 'queue', 'action' => 'ig_sb_test', 'x' => 'eins', 'back_q' => 'state=draft']);
    t($r['code'] === 302 && preg_match('#Location: socialbot\.php\?tab=queue&state=draft&msg=DASH-AKTION\+ig_sb_test\+eins#', $r['head']), 'POST mit Token → Modul, danach Weiterleitung (PRG) mit Meldung');
    $r = req('/socialbot.php', $ji, ['tab' => 'queue', 'action' => 'ig_sb_test', 'x' => 'bad']);
    t($r['code'] === 302 && str_contains($r['head'], '&error=Eingabe+ung'), 'Prüffehler des Moduls → Meldung');
    t(req('/socialbot.php', $ji, ['action' => 'users_delete'])['code'] === 400 && req('/socialbot.php', $ji, ['action' => 'ig_a'])['code'] === 400, 'Nur angemeldete Dashboard-Aktionen (keine fremden, keine Admin-Aktionen)');
    t(req('/socialbot.php', $jn, ['tab' => 'queue', 'action' => 'ig_sb_test'])['code'] === 403, 'POST ohne Recht → 403');
    $r = req('/socialbot.php', $ji, ['tab' => 'queue', 'action' => 'ig_sb_test', 'back_q' => "x\r\nSet-Cookie: a=b"]);
    t($r['code'] === 302 && !str_contains($r['head'], 'Set-Cookie: a=b'), 'back_q wird geprüft (keine Kopfzeilen-Einschleusung)');
    // Vorschaubilder
    $r = req('/socialbot.php?thumb=' . str_repeat('a', 32) . '.jpg', $ji);
    t($r['code'] === 200 && str_contains($r['head'], 'Content-Type: image/jpeg') && str_contains($r['head'], 'no-store') && $r['body'] === "\xFF\xD8\xFFtest", 'Vorschaubild über die Seite (privat, nicht zwischengespeichert)');
    t(req('/socialbot.php?thumb=../../etc/passwd', $ji)['code'] === 404 && req('/socialbot.php?thumb=' . str_repeat('b', 32) . '.jpg', $ji)['code'] === 404
      && req('/socialbot.php?thumb=' . str_repeat('a', 32) . '.jpg', $jn)['code'] === 403, 'Vorschaubild: nur gültige Namen, nur mit Recht');
} finally {
    proc_terminate($proc);
}
// Admin-Karte verlinkt die Seite
t(str_contains((string)file_get_contents($ROOT . '/inc/admin/ext_tab.php'), 'ext_dashboard($tab)'), 'Admin-Bereich „📸 Instagram“ verlinkt das Dashboard');
echo "\nsocialbot_test ($engine): " . ($n - $fails) . " ok, $fails Fehler\n";
exit($fails ? 1 : 0);
