<?php
/**
 * Tests für Admin → 🖥 Server: Karte „☁ Cloud-Kopie der Backups“ (inc/admin/cloud_card.php).
 * Nur Mock-Werte (status.json → „cloud“ wie vom Root-Agent) – kein echter Server, keine echten Konten.
 * Die Karte liest nur JSON; der Test läuft trotzdem wie alle anderen auf beiden Treibern:
 *   php tools/tests/cloud_card_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/cloud_card_test.php     (gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gncc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/server_tab.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$now = 1796000000;

t(sv_cloud_card(null) === '', 'alter Agent (ohne „cloud“) → keine Karte');
$h = sv_cloud_card(['configured' => false], $now);
t(str_contains($h, 'Nicht eingerichtet.') && str_contains($h, '<code>ghostnode cloud einrichten</code>'), 'nicht eingerichtet → Hinweis auf ghostnode cloud einrichten');
t(str_contains($h, 'sz-s') && substr_count($h, '<div') === substr_count($h, '</div>'), 'Karte mit Größenklasse, Tags geschlossen');

$c = ['configured' => true, 'enabled' => true, 'remote' => 'gdrive', 'type' => 'drive', 'dir' => 'ghostnode-backups', 'keep' => 14, 'rclone' => true,
      'last' => ['time' => $now - 3600, 'rc' => 0, 'file' => 'ghostnode-2026-12-01_0317.tar.age', 'size' => 5 * 1048576, 'count' => 14, 'ok_time' => $now - 3600, 'msg' => 'ok'],
      'ok_time' => $now - 3600, 'count' => 14];
$h = sv_cloud_card($c, $now);
t(str_contains($h, '● an') && str_contains($h, 'Google Drive') && str_contains($h, '<code>gdrive:ghostnode-backups</code>'), 'eingerichtet: an, Anbieter, Ziel');
t(str_contains($h, '14 Backups') && str_contains($h, '✔ ok') && str_contains($h, 'ghostnode-2026-12-01_0317.tar.age') && str_contains($h, '5,0 MB'), 'letzter Lauf, Datei, Größe, Anzahl in der Cloud');
t(!str_contains($h, 'role="alert"') && substr_count($h, '<div') === substr_count($h, '</div>'), 'frischer Erfolg → keine Warnung, Tags geschlossen');

$old = $c; $old['ok_time'] = $now - 3 * 86400; $old['last']['ok_time'] = $old['ok_time'];
t(str_contains(sv_cloud_card($old, $now), 'Seit mehr als 2 Tagen keine erfolgreiche Cloud-Kopie'), 'letzter Erfolg vor 3 Tagen → Warnung (wie ghostnode check)');
$never = $c; $never['ok_time'] = null; $never['last'] = ['time' => $now - 60, 'rc' => 2, 'file' => 'ghostnode-2026-12-01_0317.tar', 'size' => 0, 'msg' => 'abgelehnt: neuestes Backup ist unverschlüsselt'];
$h = sv_cloud_card($never, $now);
t(str_contains($h, '✖ abgelehnt') && str_contains($h, 'neuestes Backup ist unverschlüsselt') && str_contains($h, 'noch nie') && str_contains($h, 'role="alert"'), 'unverschlüsselt abgelehnt → rot, Grund, „noch nie“, Warnung');
$off = $c; $off['enabled'] = false; $off['ok_time'] = null; $off['last'] = null;
$h = sv_cloud_card($off, $now);
t(str_contains($h, '● aus') && !str_contains($h, 'role="alert"') && str_contains($h, 'noch keiner'), 'ausgeschaltet → „aus“, keine Warnung');
$nor = $c; $nor['rclone'] = false;
t(str_contains(sv_cloud_card($nor, $now), 'rclone fehlt'), 'rclone fehlt → Hinweis');

$bad = ['configured' => true, 'enabled' => true, 'remote' => '<script>x</script>', 'type' => '<b>', 'dir' => '"><img src=x>', 'keep' => '9; drop',
        'last' => ['time' => 'x', 'rc' => 1, 'file' => '<i>f</i>', 'msg' => '<script>alert(1)</script>'], 'ok_time' => 'x'];
$h = sv_cloud_card($bad, $now);
t(!str_contains($h, '<script') && !str_contains($h, '<img') && !str_contains($h, '<i>') && str_contains($h, '&lt;script&gt;'), 'fremde Werte werden escaped');
t(str_contains($h, '>?<') && str_contains($h, '>9 Backups<'), 'unbekannter Typ → ?, Anzahl nur als Zahl');
t(!preg_match('/token|secret|passw/i', sv_cloud_card($c, $now)), 'Karte zeigt keine Zugangsdaten');

$tab = file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/cloud_card.php'") && str_contains($tab, "sv_cloud_card(\$s['cloud'] ?? null)"), 'Server-Bereich: Karte neben den Backups');
$dict = file_get_contents(__DIR__ . '/../../assets/js/site-dict.js');
t(str_contains($dict, '"Cloud-Kopie der Backups":"Cloud copy of the backups"') && str_contains($dict, '"Letzter Erfolg"'), 'Texte im Wörterbuch (i18n-build gelaufen)');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
