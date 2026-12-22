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
t(str_contains($h, 'sz-m') && substr_count($h, '<div') === substr_count($h, '</div>'), 'Karte mit Größenklasse, Tags geschlossen');

// ältere Agents (vor 9.6): nur Einzelfelder → ein Ziel „1“
$c = ['configured' => true, 'enabled' => true, 'remote' => 'gdrive', 'type' => 'drive', 'dir' => 'ghostnode-backups', 'keep' => 14, 'rclone' => true,
      'last' => ['time' => $now - 3600, 'rc' => 0, 'file' => 'ghostnode-2026-12-01_0317.tar.age', 'size' => 5 * 1048576, 'count' => 14, 'ok_time' => $now - 3600, 'msg' => 'ok'],
      'ok_time' => $now - 3600, 'count' => 14];
$h = sv_cloud_card($c, $now);
t(str_contains($h, '● an') && str_contains($h, 'Google Drive') && str_contains($h, '<code class="small">gdrive:ghostnode-backups</code>') && str_contains($h, '<b>1</b>'), 'alter Agent: ein Ziel „1“ mit Anbieter und Ziel');
t(str_contains($h, '14 / 14') && str_contains($h, '● an · ok') && str_contains($h, '<td>–</td>'), 'letzter Lauf, Anzahl/Aufbewahren, ohne Gesamtgröße „–“');
t(!str_contains($h, 'role="alert"') && substr_count($h, '<div') === substr_count($h, '</div>') && str_contains($h, 'sz-m'), 'frischer Erfolg → keine Warnung, Tags geschlossen, Größe M');
t(str_contains($h, '<th scope="col">Letzter Erfolg</th>') && str_contains($h, '<th scope="col">Größe</th>') && str_contains($h, 'sv-p-scroll'), 'Tabelle mit Spaltenköpfen, waagerecht scrollbar');

// ab 9.6: mehrere Ziele
$tg = fn(array $o) => $o + ['name' => '1', 'enabled' => true, 'remote' => 'gdrive', 'type' => 'drive', 'dir' => 'gn', 'keep' => 14, 'lock_days' => 0,
    'last' => ['time' => $now - 3600, 'rc' => 0, 'file' => 'ghostnode-x.tar.age', 'size' => 10, 'msg' => 'ok'], 'ok_time' => $now - 3600, 'count' => 14, 'total' => 70 * 1048576, 'client' => 'eigen'];
$m = ['configured' => true, 'rclone' => true, 'targets' => [
    $tg([]),
    $tg(['name' => 's3', 'remote' => 'hetzner', 'type' => 's3', 'dir' => 'bucket/gn', 'keep' => 7, 'lock_days' => 30, 'count' => 9, 'total' => 3 * 1073741824]),
    $tg(['name' => 'alt', 'enabled' => false, 'type' => 'sftp', 'last' => null, 'ok_time' => null, 'count' => null, 'total' => null]),
]];
$h = sv_cloud_card($m, $now);
t(substr_count($h, '<tr><td><b>') === 3 && str_contains($h, '<b>s3</b>') && str_contains($h, '<b>alt</b>'), 'mehrere Ziele: eine Zeile je Ziel');
t(str_contains($h, '2 von 3 Zielen an') && str_contains($h, '70,0 MB') && str_contains($h, '3,0 GB') && str_contains($h, '9 / 7'), 'Zusammenfassung, Gesamtgröße je Ziel, Anzahl');
t(str_contains($h, 'Object Lock 30 Tage') && str_contains($h, 'Object Lock aktiv') && str_contains($h, 'S3-kompatibel'), 'S3 mit Object Lock → Tage + Hinweis „aktiv“');
t(str_contains($h, '● aus') && !str_contains($h, 'role="alert"'), 'ausgeschaltetes Ziel → „aus“, keine Warnung');
$m2 = $m; $m2['targets'][1]['lock_days'] = 0;
t(str_contains(sv_cloud_card($m2, $now), 'Tipp für S3: Object Lock') && str_contains(sv_cloud_card($m2, $now), 'ghostnode cloud einrichten s3'), 'S3 ohne Object Lock → Tipp mit dem Namen des Ziels');
$m3 = $m; $m3['targets'][0]['client'] = 'standard';
$h = sv_cloud_card($m3, $now);
t(str_contains($h, '<b>1</b>: Google Drive nutzt die Standard-client_id') && str_contains($h, 'role="alert"'), 'Drive mit Standard-client_id → Warnung');
$m4 = $m; $m4['targets'][1]['ok_time'] = $now - 3 * 86400; $m4['targets'][1]['last']['rc'] = 1; $m4['targets'][1]['last']['msg'] = 'Hochladen fehlgeschlagen: x';
$h = sv_cloud_card($m4, $now);
t(str_contains($h, '<b>s3</b>: <span>Hochladen fehlgeschlagen: x</span>') && str_contains($h, '<b>s3</b>: Seit mehr als 2 Tagen keine erfolgreiche Cloud-Kopie') && str_contains($h, '● an · Fehler')
  && !str_contains($h, '<b>1</b>: Seit'), 'Fehler bei einem Ziel → Warnung nur für dieses Ziel');
$m5 = $m; $m5['targets'][0]['last'] = ['time' => $now - 60, 'rc' => 2, 'msg' => 'abgelehnt: neuestes Backup ist unverschlüsselt']; $m5['targets'][0]['ok_time'] = null;
$h = sv_cloud_card($m5, $now);
t(str_contains($h, '● an · abgelehnt') && str_contains($h, 'neuestes Backup ist unverschlüsselt') && str_contains($h, 'noch nie'), 'unverschlüsselt abgelehnt → rot, Grund, „noch nie“');
$m6 = $m; $m6['rclone'] = false;
t(str_contains(sv_cloud_card($m6, $now), 'rclone fehlt'), 'rclone fehlt → Hinweis');
$h = sv_cloud_card(['configured' => true, 'targets' => []], $now);
t(str_contains($h, 'Nicht eingerichtet.'), 'leere Zielliste → nicht eingerichtet');
$many = $m; $many['targets'] = array_fill(0, 30, $tg([]));
t(substr_count(sv_cloud_card($many, $now), '<tr><td><b>') === 20, 'höchstens 20 Ziele angezeigt');

$bad = ['configured' => true, 'rclone' => true, 'targets' => [['name' => '<b>x', 'enabled' => true, 'remote' => '<script>x</script>', 'type' => '<b>', 'dir' => '"><img src=x>', 'keep' => '9; drop',
        'lock_days' => '5<i>', 'count' => '3"', 'total' => 'x', 'client' => '<s>',
        'last' => ['time' => 'x', 'rc' => 1, 'file' => '<i>f</i>', 'msg' => '<script>alert(1)</script>'], 'ok_time' => 'x'], 'kein array']];
$h = preg_replace('#<img class="gn-pi"[^>]*>#', '', sv_cloud_card($bad, $now));   // Kartenbilder gehören zur Seite
t(!str_contains($h, '<script') && !str_contains($h, '<img') && !str_contains($h, '<i>') && !str_contains($h, '<s>') && str_contains($h, '&lt;script&gt;'), 'fremde Werte werden escaped');
t(str_contains($h, '<b>?</b>') && str_contains($h, '<td>?</td>') && !str_contains($h, 'Object Lock') && !str_contains($h, '9; drop'), 'ungültiger Name/Typ → ?, Zahlen nur als Zahl');
t(!preg_match('/token|secret|passw/i', sv_cloud_card($m, $now)), 'Karte zeigt keine Zugangsdaten');

$tab = file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/cloud_card.php'") && str_contains((string)file_get_contents(__DIR__ . '/../../inc/admin/backup_tab.php'), "sv_cloud_card(\$s['cloud'] ?? null, null, 'xl')"), 'Bereich Backup: Karte neben den Backups (früher im Server-Bereich)');
$dict = file_get_contents(__DIR__ . '/../../assets/js/site-dict.js');
t(str_contains($dict, '"Cloud-Kopie der Backups":"Cloud copy of the backups"') && str_contains($dict, '"Letzter Erfolg"') && str_contains($dict, '"# von # Zielen an"')
  && str_contains($dict, '"Object Lock # Tage"') && str_contains($dict, '"Google Drive nutzt die Standard-client_id von rclone – sie wird # abgeschaltet.'), 'Texte im Wörterbuch (i18n-build gelaufen)');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
