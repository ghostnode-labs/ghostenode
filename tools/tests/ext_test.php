<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6: Tests für den Lader optionaler Zusatzmodule (inc/modules/ext.php) und die Admin-Karte „📸 Instagram“ (inc/admin/ext_tab.php).
 * Nur Testdaten: Wegwerf-Datenordner, Platzhalter-Module in einem Wegwerf-Ordner (GN_EXT_DIR) – kein echtes Modul, kein Netz.
 *   php tools/tests/ext_test.php                 (SQLite)
 *   php my.php tools/tests/ext_test.php          (dieselben Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 * Jeder Fall läuft in einem eigenen PHP-Prozess (ein geladenes Modul bleibt sonst bis zum Ende geladen).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$ROOT = dirname(__DIR__, 2);

// ---------- Unterprozess: ein Fall ----------
$case = '';
foreach (array_slice($argv, 1) as $a) if (strpos($a, '--case=') === 0) $case = substr($a, 7);
if ($case !== '') {
    $tmp = (string)getenv('EXT_T_TMP');
    define('DATA_DIR', $tmp . '/data-' . $case);
    @mkdir(DATA_DIR, 0700, true);
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
    if (getenv('EXT_T_MYSQL')) $GLOBALS['__db_cfg'] = json_decode((string)getenv('EXT_T_MYSQL'), true);
    require $ROOT . '/inc/core/pages.php';
    require $ROOT . '/inc/admin/ext_tab.php';
    require_once $ROOT . '/inc/core/tasks.php';
    $out = ['state' => ext_state('instagram'), 'actions' => ext_admin_actions(), 'card' => ext_admin_card('instagram'), 'task' => ext_tasks_run()];
    try { $out['post'] = admin_ext_post('ig_test', []); } catch (Throwable $e) { $out['post_err'] = get_class($e) . ': ' . $e->getMessage(); }
    ob_start(); admin_ext_view('instagram'); $out['view'] = ob_get_clean();
    $out['site_ok'] = setting('site_title', 'x') !== '' && site_db() instanceof PDO;   // Webseite läuft weiter
    $out['task_run'] = task_run('ext');
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- Haupttest ----------
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$tmp = sys_get_temp_dir() . '/gnext-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
register_shutdown_function(function () use ($tmp) { exec('rm -rf ' . escapeshellarg($tmp)); });
$engine = isset($GLOBALS['__db_cfg']) ? 'MySQL' : 'SQLite';
$run = function (string $case, ?string $module) use ($tmp) {
    $dir = $tmp . '/ext-' . $case;
    @mkdir($dir . '/instagram', 0700, true);
    if ($module !== null) file_put_contents($dir . '/instagram/module.php', $module);
    $env = 'EXT_T_TMP=' . escapeshellarg($tmp) . ' GN_EXT_DIR=' . escapeshellarg($dir) . (isset($GLOBALS['__db_cfg']) ? ' EXT_T_MYSQL=' . escapeshellarg(json_encode($GLOBALS['__db_cfg'])) : '');
    $raw = shell_exec($env . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --case=' . $case . ' 2>&1');
    $j = json_decode((string)$raw, true);
    if (!is_array($j)) { echo "  (Ausgabe: " . substr((string)$raw, 0, 400) . ")\n"; return []; }
    return $j;
};

// Modul fehlt
$r = $run('missing', null);
t(($r['state']['state'] ?? '') === 'missing' && $r['actions'] === [] && strpos($r['card'], 'Modul nicht installiert') !== false && strpos($r['card'], 'ghostnode instagram schluessel') !== false, 'Ohne Modul: Zustand „missing“, keine Aktionen, Karte „Modul nicht installiert“ mit Anleitung');
t(strpos($r['card'], 'sz-m') !== false && strpos($r['view'], 'Modul nicht installiert') !== false && $r['task'] === 'keine Zusatzmodule installiert' && $r['task_run'] === $r['task'], 'Ohne Modul: Admin-Bereich + Aufgabe „Zusatzmodule“ laufen ohne Fehler (' . $engine . ')');
t(strpos($r['post_err'] ?? '', 'InvalidArgumentException: Modul nicht installiert') === 0 && !empty($r['site_ok']), 'Ohne Modul: Aktionen abgelehnt, Webseite läuft unverändert');

// Modul vorhanden
$good = <<<'PHP'
<?php
if (!defined('APP_ROOT')) exit;
function igt_view($u) { echo '<div class="panel sz-xl">TESTMODUL-ANSICHT</div>'; }
function igt_post($a, $in) { return 'TESTMODUL-AKTION ' . $a; }
function igt_task() { return 'TESTMODUL-AUFGABE'; }
ext_register('instagram', ['api' => 1, 'version' => '9.9.9', 'admin_view' => 'igt_view', 'admin_post' => 'igt_post', 'task' => 'igt_task',
    'actions' => ['ig_test', 'ig_other', 'users_delete', 'IG_bad', 'ig_' . str_repeat('x', 60)]]);
ext_register('fremd', ['api' => 1]);
PHP;
$r = $run('ready', $good);
t(($r['state']['state'] ?? '') === 'ready' && $r['state']['version'] === '9.9.9' && $r['card'] === '', 'Mit Modul: Zustand „ready“, Version, keine Fehlkarte');
t($r['actions'] === ['ig_test' => 'instagram.manage', 'ig_other' => 'instagram.manage'], 'Nur Aktionen mit Präfix ig_ (gültiger Name), immer mit Recht instagram.manage – nie fremde Aktionen');
t(($r['post'] ?? '') === 'TESTMODUL-AKTION ig_test' && strpos($r['view'], 'TESTMODUL-ANSICHT') !== false && $r['task'] === 'TESTMODUL-AUFGABE', 'Mit Modul: Aktion, Ansicht und Aufgabe gehen an das Modul');

// fehlerhaftes Modul
$r = $run('broken', "<?php\nthrow new RuntimeException('kaputt');\n");
t(($r['state']['state'] ?? '') === 'error' && strpos($r['state']['error'], 'kaputt') !== false && strpos($r['card'], 'Fehler') !== false && !empty($r['site_ok']) && $r['actions'] === [], 'Fehlerhaftes Modul: Fehler in der Karte, Webseite läuft weiter');
$r = $run('api', "<?php\next_register('instagram', ['api' => 2]);\n");
t(($r['state']['state'] ?? '') === 'error' && strpos($r['state']['error'], 'API 2') !== false, 'Falsche API-Version → nicht geladen');
$r = $run('silent', "<?php\n// meldet sich nicht an\n");
t(($r['state']['state'] ?? '') === 'error' && strpos($r['state']['error'], 'nicht angemeldet') !== false, 'Modul ohne Anmeldung → nicht geladen');

// Verdrahtung in der Webseite
$admin = (string)file_get_contents($ROOT . '/admin.php');
t(strpos($admin, "require_once __DIR__ . '/inc/admin/ext_tab.php';") !== false && strpos($admin, '+ ext_admin_actions();') !== false && strpos($admin, 'EXT_ADMIN_TABS + [') !== false
  && strpos($admin, 'admin_ext_view($tab)') !== false && strpos($admin, 'ext_module_for_action($act) !== null') !== false, 'admin.php: Bereich, Rechte-Tabelle und Aktionen verdrahtet');
$ht = (string)file_get_contents($ROOT . '/.htaccess'); $gi = (string)file_get_contents($ROOT . '/.gitignore');
t(preg_match('#RedirectMatch 404 \^\.\*/\([a-z|]*\bext\b[a-z|]*\)/\.\*\$#', $ht) && preg_match('/^ext\/$/m', $gi), 'ext/ nie direkt abrufbar (.htaccess) und nie in Git (.gitignore)');
$site = (string)file_get_contents($ROOT . '/inc/core/site.php'); $tasks = (string)file_get_contents($ROOT . '/inc/core/tasks.php');
t(strpos($site, "'instagram.manage'") !== false && strpos($tasks, "'ext'       => ['🧩', 'Zusatzmodule'") !== false && strpos($tasks, "case 'ext':") !== false, 'Recht instagram.manage + Aufgabe „🧩 Zusatzmodule“');

echo "\next_test ($engine): " . ($n - $fails) . " ok, $fails Fehler\n";
exit($fails ? 1 : 0);
