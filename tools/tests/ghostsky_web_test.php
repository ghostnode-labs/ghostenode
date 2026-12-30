<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** GhostSky auf der Webseite: Statusprüfung und Datenschutz-Zeile nur, wenn eingerichtet.   php tools/tests/ghostsky_web_test.php */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsky-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['SCRIPT_NAME'] = '/status.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/common.php';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/status.php';
require_once $root . '/inc/modules/ghostsky.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; if (!$ok) { echo "FAIL $name\n"; $fails++; } }
$f = $tmp . '/sky.public';
putenv("GN_SKY_PUBLIC=$f");
if (!auth_account()) auth_create('owner' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Test');   // ohne Konto leitet die Seite zur Einrichtung
file_put_contents($tmp . '/router.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); ' . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '') . 'chdir(' . var_export($root, true) . '); $_SERVER["SCRIPT_NAME"] = "/datenschutz.php"; require "datenschutz.php";');
$page = function () use ($tmp): string {   // datenschutz.php über den eingebauten PHP-Server (nur 127.0.0.1)
    $sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
    $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
    for ($i = 0; $i < 50 && !($c = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
    $html = (string)@file_get_contents('http://127.0.0.1:' . $port . '/datenschutz.php');
    proc_terminate($proc); proc_close($proc);
    return $html;
};

t(gsky_conf() === null && gsky_datenschutz() === null, 'ohne sky.public: nicht eingerichtet');
$html = $page();
t(str_contains($html, 'GhostPush') && !str_contains($html, 'GhostSky'), 'Datenschutz ohne GhostSky: keine Zeile');
t(!isset(st_public_services()['sky']), 'Status ohne GhostSky: keine Prüfung');

file_put_contents($f, "# x\nSKY_URL='https://sky.example.org'\nSKY_APPVIEW='https://api.bsky.app'\nSKY_RELAY='https://bsky.network,https://relay1.eurosky.network'\nSKY_PLC='https://plc.directory'\n");
$c = gsky_conf();
t($c !== null && $c['SKY_URL'] === 'https://sky.example.org', 'sky.public gelesen');
$x = st_public_services()['sky'] ?? null;
t($x !== null && $x[1] === 'GhostSky' && $x[3] === 'https://sky.example.org/xrpc/_health' && $x[4] === '2xx', 'Status prüft /xrpc/_health');
$row = gsky_datenschutz();
t($row !== null && count($row) === 6, 'Zeile mit sechs Spalten');
t(str_contains($row[3], 'api.bsky.app – Bluesky Social, PBC (USA)') && str_contains($row[3], 'relay1.eurosky.network – Eurosky, Stichting Modal (Niederlande)') && str_contains($row[3], 'plc.directory'), 'Empfänger mit Betreiber und Land');
t(!str_contains(implode(' ', $row), 'CLOUD Act'), 'keine US-Warnkennzeichnung');
$all = implode(' ', $row);
t(str_contains($all, 'Abrufe') && str_contains($all, 'Mitteilungen'), 'nicht öffentliche Nutzung genannt');
t(str_contains($row[3], 'Chat-Dienst von api.bsky.chat – Bluesky Social, PBC (USA)'), 'Direktnachrichten über den Chat-Dienst');
t(str_contains($row[5], 'Verlauf deiner Handles') && str_contains($row[5], 'öffentlichen Schlüssel dauerhaft'), 'PLC-Verlauf bleibt öffentlich');
t(str_contains($row[5], '3 Dateien zu je 10 MB') && str_contains($row[5], '14 Tage'), 'Protokoll-Fristen wie eingestellt');
t(str_contains($row[4], 'Art. 49 Abs. 1 lit. b') && !preg_match('/zertifi|Data Privacy Framework|Angemessenheit/iu', $all), 'Drittland: nur Art. 49, keine Zertifizierung behauptet');
$help = (string)file_get_contents($root . '/docs/hilfe/de/ghostsky.md');
t(str_contains($help, 'Beiträge, Profil, Likes und Follows sind öffentlich') && !str_contains($help, 'Alles auf GhostSky') && str_contains($help, 'gilt nur auf unserem Server'), 'Hilfe: was öffentlich ist, Handle-Sperre nur hier');
$html = $page();
t(str_contains($html, 'GhostSky (eigener Bluesky-Server)'), 'Datenschutz mit GhostSky: Zeile da');

file_put_contents($f, "SKY_URL='https://sky.example.org\"><script>'\nSKY_APPVIEW='https://api.bsky.app'\nSKY_PLC='https://plc.directory'\n");
t(gsky_conf() === null, 'ungültige Angaben: wie nicht eingerichtet');

array_map('unlink', array_filter(glob($tmp . '/{,data/}*', GLOB_BRACE), 'is_file'));
echo ($fails ? "$fails von $n fehlgeschlagen" : "$n von $n Tests ok") . "\n";
exit($fails ? 1 : 0);
