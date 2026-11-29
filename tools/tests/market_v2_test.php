<?php
/**
 * 9.4 Plugins 2.0 im Plugin-Marktplatz (inc/modules/market.php): "format" 2 wird angenommen (grobe Prüfung von settings/panel),
 * Recht „adult“ nie im öffentlichen Marktplatz, Katalog-Einträge für Format 1 unverändert, Format 2 mit format/settings/panel,
 * Abzeichen auf market.php. Nur Testdaten (Wegwerf-Ordner).
 *   php tools/tests/market_v2_test.php           (SQLite)
 *   php my.php tools/tests/market_v2_test.php    (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmkv2-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/market.php';
require_once __DIR__ . '/../../inc/modules/market2.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
function nxp(string $tmp, array $manifest, array $files = []): string {
    $f = $tmp . '/p' . bin2hex(random_bytes(3)) . '.nxp';
    $z = new ZipArchive(); $z->open($f, ZipArchive::CREATE);
    $z->addFromString('plugin.json', json_encode($manifest)); $z->addFromString('main.js', 'module.exports = () => {};');
    foreach ($files as $k => $v) $z->addFromString($k, $v);
    $z->close();
    return $f;
}
$base = ['id' => 'v2-plugin', 'version' => '1.0.0', 'name' => 'V2', 'author' => 'T', 'permissions' => ['notify']];

try {
    // Format 1 unverändert
    $m1 = mk_inspect(nxp($tmp, ['format' => 1] + $base + ['id' => 'v1-plugin']));
    t(!isset($m1['format']) && !isset($m1['settings']) && !isset($m1['panel']), 'Format 1: Manifest-Daten wie bisher (' . $engine . ')');
    t(str_contains(err(fn() => mk_inspect(nxp($tmp, ['format' => 3] + $base))), '"format" muss 1 oder 2'), 'unbekanntes Format abgelehnt');
    // Format 2
    $m2 = mk_inspect(nxp($tmp, ['format' => 2] + $base + ['settings' => [['id' => 'a', 'type' => 'toggle'], ['id' => 'b', 'type' => 'color']], 'panel' => ['file' => 'ui/panel.html']], ['ui/panel.html' => '<p>hi</p>']));
    t($m2['format'] === 2 && $m2['settings'] === 2 && $m2['panel'] === true, 'Format 2: format, Anzahl Einstellungen, Panel');
    t(str_contains(err(fn() => mk_inspect(nxp($tmp, ['format' => 2] + $base + ['panel' => ['file' => 'fehlt.html']]))), '"panel"'), 'Panel-Datei muss im Paket sein');
    t(str_contains(err(fn() => mk_inspect(nxp($tmp, ['format' => 2] + $base + ['panel' => ['file' => 'main.js']]))), '"panel"'), 'Panel nur .html');
    t(str_contains(err(fn() => mk_inspect(nxp($tmp, ['format' => 2] + $base + ['settings' => ['x' => 1]]))), '"settings"'), 'settings muss eine Liste sein');
    t(str_contains(err(fn() => mk_inspect(nxp($tmp, ['format' => 2] + $base + ['settings' => array_fill(0, 41, ['id' => 'a', 'type' => 'toggle'])]))), '40'), 'höchstens 40 Felder');
    // 🔞 nie öffentlich
    t(str_contains(err(fn() => mk_inspect(nxp($tmp, ['format' => 2] + array_merge($base, ['permissions' => ['adult']])))), 'nicht angenommen'), 'Recht „adult“ im öffentlichen Marktplatz abgelehnt');
    t(str_contains(err(fn() => mk_inspect(nxp($tmp, ['format' => 1] + array_merge($base, ['permissions' => ['adult']])))), 'nicht angenommen'), '… auch in Format 1');
    // Katalog: Format 1 unverändert, Format 2 mit Zusatzfeldern
    $f1 = nxp($tmp, ['format' => 1] + $base + ['id' => 'v1-plugin']);
    $f2 = nxp($tmp, ['format' => 2] + $base + ['settings' => [['id' => 'a', 'type' => 'toggle']], 'panel' => ['file' => 'panel.html']], ['panel.html' => '<p>x</p>']);
    foreach ([[$f1, 'v1-plugin'], [$f2, 'v2-plugin']] as [$f, $id]) {
        $m = mk_inspect($f); copy($f, mk_dir() . '/pkg/' . $id . '-1.0.0.nxp');
        mk_update(function (array &$all) use ($m, $f, $id) { $all[$id] = ['id' => $id, 'owner' => 1, 'created' => time(), 'downloads' => 0, 'category' => 'tools',
            'versions' => [$m + ['sha256' => hash_file('sha256', $f), 'size' => filesize($f), 'uploaded' => time(), 'by' => 1, 'status' => 'approved', 'changelog' => '', 'note' => '']]]; });
    }
    $idx = json_decode(mk_index()['index'], true);
    $by = array_column($idx['plugins'], null, 'id');
    t($idx['format'] === 1 && array_keys($by['v1-plugin']) === ['id', 'name', 'version', 'author', 'description', 'icon', 'category', 'apps', 'tags', 'permissions', 'groups', 'nexus', 'd2nexus', 'homepage', 'size', 'sha256', 'updated', 'downloads', 'changelog', 'url'], 'Katalog: Format-1-Eintrag unverändert');
    t(($by['v2-plugin']['format'] ?? 0) === 2 && $by['v2-plugin']['settings'] === 1 && $by['v2-plugin']['panel'] === true, 'Katalog: Format 2 mit format/settings/panel');
    // Übersicht auf market.php (Abzeichen)
    $items = array_column(array_filter(mkt_catalog(), fn($i) => $i['type'] === 'plugin'), null, 'ref');
    t(($items['v2-plugin']['extra']['format'] ?? 0) === 2 && $items['v2-plugin']['extra']['panel'] === true && ($items['v1-plugin']['extra']['format'] ?? 0) === 1, 'Übersicht: format/settings/panel je Plugin');
    $src = (string)file_get_contents(APP_ROOT . '/market.php');
    t(str_contains($src, '✦ Plugins 2.0') && str_contains($src, '$v2Chips($x)'), 'market.php zeigt das Plugins-2.0-Abzeichen');
} catch (Throwable $e) { t(false, 'Ausnahme: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine()); }

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($n - $fails) . '/' . $n . " Tests bestanden ($engine)\n";
exit($fails ? 1 : 0);
