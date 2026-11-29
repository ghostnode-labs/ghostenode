<?php
/**
 * Tests für Admin → 🖥 Server: Warnung bei RAM- oder Plattenbelegung ab 80 % (inc/admin/server_tab.php).
 * Nur Mock-Werte (Status wie vom Root-Agent, Mock-/proc/meminfo) – kein echter Server, keine echten Konten.
 * Die Warnung hängt nicht an der Datenbank; der Test läuft trotzdem wie alle anderen auf beiden Treibern:
 *   php tools/tests/server_tab_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/server_tab_test.php     (gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsv-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/server_tab.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$GB = 1073741824;
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";

// ---------- Prozent wie df
t(abs(sv_usage_pct(80, 100) - 80.0) < 0.001, 'Anteil belegt/gesamt');
t(abs(sv_usage_pct(80, 105, 20) - 80.0) < 0.001, 'mit „frei“: belegt / (belegt + frei) wie df (reservierte Blöcke zählen nicht)');
t(sv_usage_pct(5, 0) === 0.0 && sv_usage_pct(200, 100) === 100.0, 'Grenzen 0 und 100');

// ---------- RAM
$mem = fn(float $pct) => ['total' => 62 * $GB, 'avail' => 62 * $GB * (1 - $pct / 100)];
t(sv_usage_warnings($mem(79.9), []) === [], 'RAM 79,9 % → keine Warnung');
$w = sv_usage_warnings($mem(80), []);
t(count($w) === 1 && $w[0][0] === 'warn' && strpos($w[0][1], 'Arbeitsspeicher zu 80 %') !== false, 'RAM 80 % → Warnung');
t(strpos($w[0][1], '49,6 GB von 62,0 GB') !== false, 'RAM-Warnung zeigt belegt/gesamt');
$w = sv_usage_warnings($mem(96), []);
t($w[0][0] === 'err', 'RAM ≥ 95 % → rote Meldung');
t(sv_usage_warnings(['total' => 0, 'avail' => 0], []) === [], 'kein RAM-Wert → keine Warnung');

// ---------- Platten vom Agent (je Dateisystem)
$s = ['disk' => ['total' => 100 * $GB, 'used' => 10 * $GB, 'free' => 90 * $GB],
      'disks' => [['mount' => '/', 'labels' => ['System', 'Webseite'], 'total' => 100 * $GB, 'used' => 10 * $GB, 'free' => 90 * $GB],
                  ['mount' => '/srv/daten', 'labels' => ['Datenbank', 'Backups'], 'total' => 500 * $GB, 'used' => 430 * $GB, 'free' => 70 * $GB]]];
$d = sv_disks($s, $tmp);
t(count($d) === 2 && $d[1]['label'] === 'Datenbank, Backups' && $d[1]['mount'] === '/srv/daten', 'Agent-Platten übernommen (Bezeichnungen zusammengefasst)');
$w = sv_usage_warnings($mem(50), $d);
t(count($w) === 1 && strpos($w[0][1], 'Festplatte /srv/daten (Datenbank, Backups) zu 86 % voll') !== false && strpos($w[0][1], '70,0 GB frei') !== false, 'Datenplatte 86 % → Warnung mit Pfad und freiem Platz');
$s['disks'][0]['used'] = 79.9 * $GB; $s['disks'][0]['free'] = 20.1 * $GB;
t(count(sv_usage_warnings($mem(50), sv_disks($s, $tmp))) === 1, 'Systemplatte 79,9 % → nur die Datenplatte warnt');
$s['disks'][0]['used'] = 97 * $GB; $s['disks'][0]['free'] = 3 * $GB;
$w = sv_usage_warnings($mem(85), sv_disks($s, $tmp));
t(count($w) === 3 && $w[1][0] === 'err', 'RAM + zwei volle Platten → drei Meldungen, ≥ 95 % rot');

// ---------- alter Agent (nur „disk“ für /) → Dateisystem der Webseite kommt aus PHP dazu, wenn es ein anderes ist
$old = ['disk' => ['total' => 100 * $GB, 'used' => 85 * $GB, 'free' => 15 * $GB]];
$d = sv_disks($old, $tmp);
t($d[0]['label'] === 'System' && $d[0]['mount'] === '/', 'alter Status: „/“ übernommen');
t(count($d) === 2 ? $d[1]['label'] === 'Webseite' && $d[1]['total'] == disk_total_space($tmp) : true, 'alter Status: Webseiten-Dateisystem nur, wenn anders als „/“');
t(count(sv_usage_warnings($mem(10), [$d[0]])) === 1, 'alter Status: „/“ 85 % → Warnung');
// ---------- ohne Agent (Webhosting): nur PHP-Werte
$d = sv_disks(null, $tmp);
t(count($d) === 1 && $d[0]['label'] === 'Webseite' && $d[0]['total'] > 0, 'ohne Agent: Dateisystem der Webseite über disk_*_space');
mkdir($tmp . '/proc');
file_put_contents($tmp . '/proc/meminfo', "MemTotal:       65011712 kB\nMemFree:         1000000 kB\nMemAvailable:    9000000 kB\n");
$m = sv_local_mem($tmp . '/proc');
t($m['total'] == 65011712 * 1024 && $m['avail'] == 9000000 * 1024, 'ohne Agent: RAM aus (Mock-)/proc/meminfo');
t(count(sv_usage_warnings($m, [])) === 1, 'ohne Agent: RAM 86 % → Warnung');
t(sv_local_mem($tmp . '/fehlt') === ['total' => 0.0, 'avail' => 0.0] && sv_usage_warnings(sv_local_mem($tmp . '/fehlt'), []) === [], 'ohne lesbares /proc → keine Warnung, kein Fehler');

// ---------- Ausgabe
$h = sv_usage_flash([['warn', 'A <b>'], ['err', 'B']]);
t(strpos($h, '<p class="flash warn" role="alert">A &lt;b&gt;</p>') !== false && strpos($h, '<p class="flash err" role="alert">B</p>') !== false, 'Meldungen escaped, warn/err-Klassen, role=alert');
t(sv_usage_flash([]) === '', 'keine Warnung → keine Ausgabe');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
