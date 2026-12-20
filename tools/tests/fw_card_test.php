<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Admin → 🖥 Server → 🧱 Firewall (inc/admin/fw_card.php + Aufträge in inc/admin/server_tab.php).
 * Nur Mocks: Agent-Ordner und RootAdmin-Liste liegen in einem Wegwerf-Ordner (SV_DIR / SV_SUPERUSERS_FILE), keine echte Firewall,
 * keine echten Konten. Läuft auf beiden Treibern (Einstellungen + Audit-Protokoll in der Datenbank):
 *   php tools/tests/fw_card_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/fw_card_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnfw-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();   // CLI: Sitzung vor jeder Ausgabe

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
set_setting('server_stepup', '0');
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$writeStatus = fn(array $s) => file_put_contents(SV_DIR . '/status.json', json_encode($s + ['time' => time()]));

// ---------- Argumente (gleiche Form wie Agent und Root-Script)
foreach (['25565/tcp -', '25565/tcp - Minecraft Java', '7777/udp,15000/udp,15777/udp 203.0.113.0/24 Satisfactory', '2456-2458/beide -', '9000/udp 2001:db8::/48 Über Größe',
          '1-1000/tcp 203.0.113.7'] as $a) t(sv_fw_arg_ok('fw_open', $a), "fw_open gültig: $a");
foreach (['25565;reboot/tcp - x', '25565/tcp - $(id)', '25565/tcp 1.2.3.4;id', '70000/tcp -', '2458-2456/udp -', '1-1001/tcp -', '25565/tcp -  x', "25565/tcp - x\nreboot",
          '1/tcp,2/tcp,3/tcp,4/tcp,5/tcp,6/tcp,7/tcp -', '25565/icmp -', '25565/tcp 0.0.0.0/0', '25565/tcp 1.2.3.4/33', '25565 tcp -', '25565/tcp - ' . str_repeat('x', 61),
          '025565/tcp -', '25565/tcp - `id`', '25565/tcp - <b>', '', '25565/tcp'] as $a) t(!sv_fw_arg_ok('fw_open', $a), 'fw_open abgelehnt: ' . json_encode($a));
t(sv_fw_arg_ok('fw_close', '25565/beide -') && sv_fw_arg_ok('fw_close', '15000/udp 203.0.113.0/24'), 'fw_close gültig');
t(!sv_fw_arg_ok('fw_close', '25565/tcp') && !sv_fw_arg_ok('fw_close', '25565/tcp - x') && !sv_fw_arg_ok('fw_close', '25565/tcp;id -'), 'fw_close: nur PORT/PROTO QUELLE');
t(sv_fw_arg_ok('fw_pelican', 'an') && sv_fw_arg_ok('fw_pelican', 'aus') && !sv_fw_arg_ok('fw_pelican', 'an; reboot') && !sv_fw_arg_ok('fw_pelican', ''), 'fw_pelican nur an|aus');
t(sv_arg_ok('fw_open', '25565/tcp -') && !sv_arg_ok('fw_open', '25565/tcp $(id)'), 'sv_arg_ok nutzt die Firewall-Prüfung');

// ---------- Formular → Argument
t(sv_fw_open_arg('25565', 'tcp', '', 'Minecraft Java') === '25565/tcp - Minecraft Java', 'Formular: einzelner Port');
t(sv_fw_open_arg('7777/udp, 15000/udp, 15777/udp', 'udp', '', 'Satisfactory') === '7777/udp,15000/udp,15777/udp - Satisfactory', 'Formular: Vorlage mit drei Regeln = ein Auftrag');
t(sv_fw_open_arg('9987/udp, 30033/tcp', 'udp', ' 203.0.113.5 ', '  TeamSpeak  ') === '9987/udp,30033/tcp 203.0.113.5 TeamSpeak', 'Formular: Protokoll je Port, Quelle, Leerraum');
t(sv_fw_open_arg('28015-28016', 'beide', 'alle', '') === '28015-28016/beide -', 'Formular: Bereich, beide, Quelle „alle“');
t(throws(fn() => sv_fw_open_arg('22', 'tcp', '', ''), '/geschützt \(22 \(SSH\)\)/'), 'Formular: SSH geschützt');
t(throws(fn() => sv_fw_open_arg('440-450', 'tcp', '', ''), '/geschützt/'), 'Formular: Bereich über 443 geschützt');
t(throws(fn() => sv_fw_open_arg('2222', 'tcp', '', '', [['port' => '2222', 'label' => 'SSH']]), '/geschützt/') && sv_fw_open_arg('22', 'tcp', '', '', [['port' => '2222', 'label' => 'SSH']]) === '22/tcp -',
    'Formular: geschützte Ports vom Server (SSH auf 2222)');
t(throws(fn() => sv_fw_open_arg('25565;reboot', 'tcp', '', ''), '/Ungültiger Port/') && throws(fn() => sv_fw_open_arg('$(id)', 'tcp', '', ''), '/Ungültiger Port/'), 'Formular: Einschleusung im Port');
t(throws(fn() => sv_fw_open_arg('25565', 'icmp', '', ''), '/TCP, UDP/'), 'Formular: Protokoll nur tcp|udp|beide');
t(throws(fn() => sv_fw_open_arg('25565', 'tcp', '1.2.3.4;id', ''), '/Quelle/') && throws(fn() => sv_fw_open_arg('25565', 'tcp', '0.0.0.0/0', ''), '/Quelle/'), 'Formular: ungültige Quelle');
t(throws(fn() => sv_fw_open_arg('25565', 'tcp', '', 'a$(id)'), '/Kommentar/') && throws(fn() => sv_fw_open_arg('25565', 'tcp', '', str_repeat('ä', 31)), '/Kommentar/'), 'Formular: Kommentar nur erlaubte Zeichen, höchstens 60 Bytes');
t(throws(fn() => sv_fw_open_arg('1,2,3,4,5,6,7', 'tcp', '', ''), '/Höchstens 6/') && throws(fn() => sv_fw_open_arg('', 'tcp', '', ''), '/Port oder Bereich/'), 'Formular: 1–6 Angaben');
foreach (FW_CARD_PRESETS as [$name, $ports, $proto]) t(sv_fw_arg_ok('fw_open', sv_fw_open_arg($ports, $proto, '', $name)), "Vorlage ergibt gültigen Auftrag: $name");

// ---------- Aufträge (RootAdmin, Agent-Ordner, Audit)
$pw = 'Test-Passwort-123!';
$uname = 'fwadm' . bin2hex(random_bytes(3));
$uid = auth_create($uname, $pw, 1, 'Firewall-Admin');
$x = user_load($uid);
$_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)];
t(current_user(true) !== null, 'Test-Admin angemeldet');
$writeStatus(['otp' => false, 'firewall' => ['protected' => [['port' => '22', 'label' => 'SSH']], 'rules' => []]]);
t(throws(fn() => admin_server_post('sv_fw_open', ['ports' => '25565', 'proto' => 'tcp']), '/nur RootAdmins/i') && !$reqs(), 'ohne RootAdmin-Eintrag: kein Auftrag (Port öffnen nur RootAdmins)');
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n@" . $uname . "\n");
t(sv_is_superuser(), 'RootAdmin aus der (Test-)Liste');
$msg = admin_server_post('sv_fw_open', ['ports' => '25565', 'proto' => 'tcp', 'src' => '', 'comment' => 'Minecraft Java']);
$r = $reqs();
t(str_contains($msg, 'Auftrag angenommen') && count($r) === 1 && $r[0]['action'] === 'fw_open' && $r[0]['arg'] === '25565/tcp - Minecraft Java' && $r[0]['by'] === $uname && !isset($r[0]['otp']),
    'Formular → Auftrag fw_open im Agent-Ordner');
t(str_contains(admin_server_post('sv_fw_open', ['ports' => '25565', 'proto' => 'tcp', 'comment' => 'Minecraft Java']), 'wartet schon') && count($reqs()) === 1, 'gleicher Auftrag nicht doppelt');
$a = $db->prepare("SELECT level, detail FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? ORDER BY id DESC"); $a->execute([$uname]); $row = $a->fetch(PDO::FETCH_ASSOC);
t($row && $row['level'] === 'security' && str_contains($row['detail'], 'fw_open 25565/tcp - Minecraft Java'), "Audit: Auftrag als Sicherheits-Eintrag ($engine)");
t(throws(fn() => admin_server_post('sv_fw_open', ['ports' => '443', 'proto' => 'tcp']), '/geschützt/') && count($reqs()) === 1, 'geschützter Port: kein Auftrag');
$a = $db->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'Server: Firewall-Freigabe abgelehnt' AND username = ?"); $a->execute([$uname]);
t((int)$a->fetchColumn() === 1, "Audit: abgelehnte Freigabe protokolliert ($engine)");
$clear();
sv_request('fw_close', '25565/tcp -'); sv_request('fw_pelican', 'aus');
$r = $reqs(); $acts = array_column($r, 'arg', 'action');
t(($acts['fw_close'] ?? '') === '25565/tcp -' && ($acts['fw_pelican'] ?? '') === 'aus', 'fw_close und fw_pelican als Aufträge');
t(throws(fn() => sv_request('fw_close', '25565/tcp; reboot'), '/Ungültige Angabe/') && throws(fn() => sv_request('fw_pelican', 'vielleicht'), '/Ungültige Angabe/'), 'ungültige Argumente abgelehnt');
t(throws(fn() => sv_request('fw_flush', ''), '/Unbekannter Auftrag/'), 'nur die drei Firewall-Aufträge');
$clear();
// Server-Code (Besitzerin, 2026-12-05): RootAdmin nie; normale Admins nur mit Code und nie Ports öffnen
$writeStatus(['otp' => true]);
t(!sv_needs_code('fw_open') && !sv_needs_code('fw_close') && !sv_needs_code('fw_pelican'), 'RootAdmin: Firewall-Aufträge ohne Server-Code, auch wenn er eingerichtet ist');
admin_server_post('sv_fw_open', ['ports' => '25565', 'proto' => 'tcp', 'otp' => '123 456']);
t(count($reqs()) === 1 && !isset($reqs()[0]['otp']), 'RootAdmin: Port freigeben ohne Server-Code');
$clear();
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n@jemand-anders\n");
t(sv_needs_code('fw_close') && sv_can_act(), 'normaler Admin + Server-Code eingerichtet: darf mit Code');
t(throws(fn() => sv_request('fw_close', '25565/tcp -'), '/Server-Code/') && !$reqs(), 'normaler Admin ohne Code: kein Auftrag');
sv_request('fw_close', '25565/tcp -', '123 456'); sv_request('fw_pelican', 'aus', '234567');
t(array_column($reqs(), 'otp', 'action') == ['fw_close' => '123456', 'fw_pelican' => '234567'], 'normaler Admin: schließen / Automatik aus mit Code → Code geht mit an den Agent');
$clear();
t(throws(fn() => admin_server_post('sv_fw_open', ['ports' => '25565', 'proto' => 'tcp', 'otp' => '123456']), '/nur RootAdmins/') && throws(fn() => sv_request('fw_pelican', 'an', '123456'), '/nur RootAdmins/') && !$reqs(),
    'normaler Admin: Ports öffnen / Automatik an nie – auch mit Code');
$writeStatus(['otp' => false]);
t(!sv_can_act() && throws(fn() => sv_request('fw_close', '25565/tcp -', '123456'), '/nicht eingerichtet/') && !$reqs(), 'normaler Admin ohne eingerichteten Server-Code: nur Ansicht');
file_put_contents(SV_SUPERUSERS_FILE, "# Liste\n@" . $uname . "\n");
$writeStatus(['otp' => true]);
set_setting('server_stepup', '1');
t(sv_critical('fw_open') && throws(fn() => sv_request('fw_open', '25565/tcp -', '123456'), '/ohne zweiten Faktor|Zwei-Faktor/'), 'mit Step-up: erst Passwort + 2FA');
set_setting('server_stepup', '0');

// ---------- Karte
t(str_contains(sv_fw_card(null), 'ghostnode update') && str_contains(sv_fw_card(null), 'sz-xl'), 'Karte ohne Stand: Hinweis, volle Breite (sz-xl)');
$fw = ['ufw_active' => true, 'docker' => true, 'jump' => true, 'ok' => true, 'last_sync' => time(), 'pelican' => true, 'pelican_auto' => true, 'notes' => ['ufw: 8000/tcp <b>']];
$fw = $fw + ['protected' => [['port' => '22', 'label' => 'SSH'], ['port' => '49160-49400', 'label' => 'TURN-Relais']],
    'rules' => [['proto' => 'tcp', 'port' => '25565', 'src' => 'any', 'origin' => 'manual', 'comment' => 'Minecraft <script>'],
                ['proto' => 'both', 'port' => '2456-2458', 'src' => '203.0.113.0/24', 'origin' => 'manual', 'comment' => 'Valheim'],
                ['proto' => 'both', 'port' => '27015', 'src' => 'any', 'origin' => 'pelican:2', 'comment' => 'Pelican: CS2']]];
$calls = [];
$btn = function (string $do, string $label, string $confirm = '', string $arg = '') use (&$calls) { $calls[] = [$do, $arg]; return '<button data-do="' . e($do) . '" data-arg="' . e($arg) . '">' . e($label) . '</button>'; };
$h = sv_fw_card($fw, $btn, true, false);
t(str_contains($h, '🧱 Firewall') && str_contains($h, '● ufw aktiv') && str_contains($h, 'class="panel sv-fw sz-xl"'), 'Karte: Titel, ufw-Status, 4-Spalten-Raster (sz-xl)');
t(substr_count($h, 'System 🔒') === 2 && substr_count($h, '>Manuell<') === 2 && substr_count($h, '>Pelican<') === 1, 'Karte: Herkunft System 🔒 / Manuell / Pelican');
t(in_array(['fw_close', '25565/tcp -'], $calls, true) && in_array(['fw_close', '2456-2458/beide 203.0.113.0/24'], $calls, true) && !in_array('27015', array_map(fn($c) => explode('/', $c[1])[0], $calls), true),
    'Karte: Schließen nur für manuelle Regeln (mit Quelle)');
t(str_contains($h, 'wird automatisch verwaltet') && str_contains($h, 'geschützt'), 'Karte: Pelican „wird automatisch verwaltet“, System „geschützt“');
t(in_array(['fw_pelican', 'aus'], $calls, true) && str_contains($h, 'Pelican-Ports automatisch freigeben'), 'Karte: Schalter Pelican-Automatik');
t(!str_contains($h, '<script>') && str_contains($h, 'Minecraft &lt;script&gt;') && str_contains($h, 'ufw: 8000/tcp &lt;b&gt;'), 'Karte: Texte escaped');
t(str_contains($h, 'name="action" value="sv_fw_open"') && str_contains($h, 'name="proto" value="beide"') && str_contains($h, 'name="src"') && str_contains($h, 'maxlength="60"')
    && !str_contains($h, 'name="otp"'), 'Karte: Formular Port/Protokoll/Quelle/Kommentar (ohne Server-Code, wenn nicht verlangt)');
t(str_contains(sv_fw_card($fw, $btn, true, true), 'name="otp"'), 'Karte: Feld Server-Code, wenn verlangt');
foreach (['Minecraft Java', 'Minecraft Bedrock', 'Valheim', 'Palworld', 'Terraria', 'Rust', 'Satisfactory', 'Mumble', 'TeamSpeak', 'Factorio', 'ARK', 'Project Zomboid'] as $p)
    t(str_contains($h, 'data-fw-comment="' . $p . '"'), "Vorlage: $p");
t(str_contains($h, 'data-fw-ports="7777/udp, 15000/udp, 15777/udp"') && str_contains($h, 'data-fw-ports="9987/udp, 30033/tcp"') && str_contains($h, 'data-fw-ports="7777-7778/udp, 27015/udp"'), 'Vorlagen mit mehreren Regeln');
t(substr_count($h, 'btn-gold') === 1, 'Karte: eine hervorgehobene Aktion');
$h2 = sv_fw_card($fw, null, false, false);
t(str_contains($h2, 'disabled title="Nur RootAdmins"') && !str_contains($h2, 'data-do='), 'Karte ohne RootAdmin: nur Ansicht');
$tab = (string)file_get_contents($root . '/inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/fw_card.php'") && str_contains($tab, "sv_fw_card(\$s['firewall'] ?? null") && str_contains($tab, 'assets/js/sv-fw.js'), 'Server-Bereich: Karte + Skript eingebunden');
$js = (string)file_get_contents($root . '/assets/js/sv-fw.js');
t(str_contains($js, 'data-fw-ports') && !str_contains($js, 'submit()'), 'Vorlagen füllen nur das Formular (kein automatisches Absenden)');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
