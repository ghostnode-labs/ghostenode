<?php
require_once __DIR__ . '/lib/rootsrc.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → 🌐 DNS (inc/admin/dns_tab.php + Aufträge über inc/admin/server_tab.php).
 * Nur Platzhalter: Agent-Ordner, Status und RootAdmin-Liste liegen in einem Wegwerf-Ordner (SV_DIR / SV_SUPERUSERS_FILE), keine echten
 * Nameserver, erfundene Domains und Adressen (Dokumentationsbereiche). Läuft auf beiden Treibern (Audit-Protokoll in der Datenbank):
 *   php tools/tests/dns_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/dns_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndns-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true); mkdir($tmp . '/up', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('DNS_TEST_UPLOADS', realpath($tmp . '/up'));
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
set_setting('server_stepup', '0');
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*') as $f) unlink($f); };
$SECRET = 'UGxhdHpoYWx0ZXItVFNJRy1HaG9zdE5vZGUtVGVzdDAx';   // erfundener Platzhalter – darf nie in der Ausgabe stehen
$dns = ['time' => time(), 'role' => 'primaer', 'ns1' => 'ns1.gn.example', 'ns2' => 'ns2.gn.example', 'ip4' => '203.0.113.10', 'ip6' => '2001:db8::10', 'peer_ip' => '198.51.100.20',
    'peer_ip6' => '', 'peer_ssh' => true, 'knot' => true, 'tsig' => true, 'secret' => $SECRET, 'tsig_secret' => $SECRET,
    'extern' => [['name' => 'ns1.hoster.example', 'ips' => ['192.0.2.53', '2001:db8::53'], 'xfr' => ['192.0.2.54'], 'tsig' => true, 'secret' => $SECRET],
                 ['name' => 'ns2.hoster.example', 'ips' => ['198.51.100.53'], 'xfr' => ['198.51.100.53'], 'tsig' => false],
                 ['name' => '<b>böse</b>', 'ips' => ['1.2.3.4'], 'xfr' => ['1.2.3.4'], 'tsig' => false]],
    'ns_set' => ['ns1.gn.example', 'ns2.gn.example', 'ns1.hoster.example', 'ns2.hoster.example'], 'ext_tsig' => true, 'ext_keyfile' => true, 'ext_secret' => $SECRET,
    'zones' => [
        ['domain' => 'gn.example', 'serial' => '2026120503', 'serial_ns2' => '2026120503', 'dnssec' => true, 'ds' => ['gn.example. DS 4242 13 2 abab'],
         'ext' => ['ns1.hoster.example' => '2026120502', 'ns2.hoster.example' => 'lehnt ab (REFUSED)'],
         'records' => [['name' => '@', 'ttl' => 3600, 'type' => 'A', 'value' => '203.0.113.10'], ['name' => '_dmarc', 'ttl' => 3600, 'type' => 'TXT', 'value' => 'v=DMARC1; p=quarantine'],
                       ['name' => 'x', 'ttl' => 3600, 'type' => 'TXT', 'value' => '<script>alert(1)</script>']],
         'check' => ['time' => time(), 'items' => [['level' => 'ok', 'text' => 'ns1 (203.0.113.10): Serial 2026120503'], ['level' => 'step', 'text' => '1. Nameserver umstellen']]], 'preview' => null],
        ['domain' => 'sylvan.example', 'serial' => '2026120501', 'serial_ns2' => '2026120400', 'dnssec' => false, 'ds' => [], 'records' => [], 'check' => null, 'preview' => null],
    ],
    'previews' => [['domain' => 'take.example', 'source' => 'ns.anbieter.example', 'time' => time(), 'wildcard' => true, 'covered' => ['www'], 'errors' => [],
        'records' => [['name' => '@', 'ttl' => 3600, 'type' => 'MX', 'value' => '10 mail'], ['name' => '*', 'ttl' => 3600, 'type' => 'A', 'value' => '192.0.2.200']]]]];
$writeStatus = fn(array $d) => file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false, 'dns' => $d]));
$writeStatus($dns);

// ---------- Argumente (gleiche Form wie Agent und Root-Script)
foreach ([['dns_export', ''], ['dns_zone_add', 'gn.example ghostnode'], ['dns_zone_add', 'neu.example leer'], ['dns_zone_del', 'gn.example'], ['dns_check', 'gn.example'],
          ['dns_takeover', 'gn.example'], ['dns_takeover', 'gn.example spiel7,_minecraft._tcp.spiel7'], ['dns_takeover_on', 'take.example'], ['dns_dnssec', 'gn.example aus'],
          ['dns_import', 'gn.example 0123456789abcdef'], ['dns_rr_add', 'gn.example|www|A|3600|192.0.2.1'], ['dns_rr_add', 'gn.example|@|TXT|600|v=spf1 mx -all'],
          ['dns_rr_del', 'gn.example|www|A|'], ['dns_rr_edit', 'gn.example|www|A|192.0.2.1|300|192.0.2.2'],
          ['dns_ext_add', 'ns1.hoster.example 192.0.2.53,2001:db8::53 tsig 192.0.2.54'], ['dns_ext_add', 'ns2.hoster.example 198.51.100.53 ohne'], ['dns_ext_del', 'ns1.hoster.example']] as [$a, $x]) t(sv_arg_ok($a, $x), "gültig: $a $x");
foreach ([['dns_ext_add', 'ns1.hoster.example 192.0.2.53'], ['dns_ext_add', 'ns1.hoster.example 192.0.2.53 tsig;id'], ['dns_ext_add', 'ns1.hoster.example 10.0.0.0/8 tsig'],
          ['dns_ext_add', 'ns1.hoster.example 0.0.0.0 ohne'], ['dns_ext_add', 'ns1.hoster.example :: ohne'], ['dns_ext_add', 'ns1.hoster.example 2001:DB8::1 ohne'],
          ['dns_ext_add', 'ns1.hoster.example 2001:db8:0::1 ohne'], ['dns_ext_add', 'ns1.hoster.example 1.2.3.4,1.2.3.4 ohne'], ['dns_ext_add', 'ns1.hoster.example 01.2.3.4 ohne'],
          ['dns_ext_add', 'ns1.hoster.example 1.1.1.1,2.2.2.2,3.3.3.3,4.4.4.4,5.5.5.5 ohne'], ['dns_ext_add', 'ns1.hoster.example 192.0.2.53 tsig --ip=1.2.3.4'],
          ['dns_ext_add', 'ns1.hoster.example 192.0.2.53 ja'], ['dns_ext_add', '-x.example 192.0.2.53 ohne'], ['dns_ext_add', 'ns1.hoster.example 192.0.2.53, ohne'],
          ['dns_ext_del', 'ns1.hoster.example x'], ['dns_ext_del', 'NS1.hoster.example']] as [$a, $x]) t(!sv_arg_ok($a, $x), 'abgelehnt (gleich wie im Agent): ' . $a . ' ' . $x);
t(sv_dns_ips_norm(' 192.0.2.53 ; 2001:DB8:0:0::53, 192.0.2.53') === '192.0.2.53,2001:db8::53' && sv_dns_ips_norm('192.0.2.1/24') === null && sv_dns_ips_norm('') === null, 'Adressen aus dem Formular vereinheitlicht (IPv6 kurz/klein, ohne Doppelte)');
t(in_array('dns_ext_add', SV_SUPERUSER_ONLY, true) && in_array('dns_ext_del', SV_SUPERUSER_ONLY, true) && sv_superuser_only('dns_ext_add', 'x') && in_array('dns_ext_add', SV_DNS_ACTIONS, true), 'externe Nameserver: nur RootAdmins (wie im Agent)');
$agentSrc = (string)root_src($root);
t((bool)preg_match("/^SUPERUSER_ONLY = \{[^}]*'dns_ext_add', 'dns_ext_del',?[^}]*\}/ms", $agentSrc), 'Agent hat dieselben RootAdmin-Aufträge');
foreach ([['dns_export', 'x'], ['dns_zone_add', 'gn.example;id'], ['dns_zone_add', 'GN.example'], ['dns_zone_add', 'gn.example böse'], ['dns_dnssec', 'gn.example an --ja'],
          ['dns_takeover', 'gn.example $(id)'], ['dns_takeover', 'gn.example @'], ['dns_import', 'gn.example ../../x'], ['dns_rr_add', 'gn.example|www|PTR|3600|x.'],
          ['dns_rr_add', 'gn.example|www|A|30|1.2.3.4'], ['dns_rr_add', 'gn.example|w w|A|3600|1.2.3.4'], ['dns_rr_add', 'gn.example|www|TXT|3600|-all'],
          ['dns_rr_add', 'gn.example|www|TXT|3600|a"b'], ['dns_rr_add', "gn.example|www|TXT|3600|a\nb"], ['dns_rr_add', 'gn.example|www|A|3600|1.2.3.4|x'],
          ['dns_rr_add', 'gn.example|www|TXT|3600|' . str_repeat('x', 1200)], ['dns_rr_edit', 'gn.example|www|A|1.2.3.4|300']] as [$a, $x]) t(!sv_arg_ok($a, $x), 'abgelehnt: ' . $a . ' ' . json_encode($x));
foreach ([['A', '192.0.2.1'], ['AAAA', '2001:db8::1'], ['CNAME', '@'], ['CNAME', 'host.fremd.example.'], ['MX', '10 mail.gn.example.'], ['SRV', '0 5 25565 gn.example.'], ['CAA', '0 issue letsencrypt.org'],
          ['TXT', 'v=DMARC1; p=quarantine; rua=mailto:postmaster@gn.example'], ['NS', 'ns.fremd.example.']] as [$ty, $v]) t(sv_dns_value_why($ty, $v) === '', "Wert gültig: $ty $v");
foreach ([['A', '256.0.0.1'], ['A', '01.2.3.4'], ['AAAA', '1.2.3.4'], ['CNAME', 'a b'], ['MX', 'mail.'], ['MX', '70000 mail.'], ['SRV', '0 5 99999 a.'], ['SRV', '0 5 25565'],
          ['CAA', '7 issue x'], ['TXT', 'a|b'], ['TXT', 'a\\b'], ['PTR', 'x.']] as [$ty, $v]) t(sv_dns_value_why($ty, $v) !== '', "Wert abgelehnt: $ty $v");
t(sv_dns_name_rel('WWW.gn.example', 'gn.example') === 'www' && sv_dns_name_rel('gn.example.', 'gn.example') === '@' && sv_dns_name_rel('', 'gn.example') === '@' && sv_dns_name_rel('x.fremd.example.', 'gn.example') === null && sv_dns_name_rel('a;b', 'gn.example') === null, 'Name aus dem Formular → relativ');
t(sv_dns_value_norm('TXT', '"v=DKIM1; k=rsa; " "p=AB"') === 'v=DKIM1; k=rsa; p=AB' && sv_dns_value_norm('MX', ' 10   MAIL.gn.example. ') === '10 mail.gn.example.', 'Werte vereinheitlicht (TXT-Stücke, Leerraum, Kleinschreibung)');

// ---------- Konto, Rechte, RootAdmin
$pw = 'Test-Passwort-123!';
$uname = 'dnsadm' . bin2hex(random_bytes(3));
$uid = auth_create($uname, $pw, 1, 'DNS-Admin');
$x = user_load($uid);
$_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)];
t(current_user(true) !== null, 'Test-Admin angemeldet');
t(DNS_ADMIN_TABS['dns'][2] === 'system.manage' && DNS_ADMIN_ACTIONS['dns_do'] === 'system.manage' && DNS_ADMIN_ACTIONS['dns_upload'] === 'system.manage', 'Recht: system.manage für Bereich und Aktionen');
$admin = (string)file_get_contents($root . '/admin.php');
t(str_contains($admin, '+ DNS_ADMIN_ACTIONS + BK_ADMIN_ACTIONS;') && str_contains($admin, 'admin_dns_post($act, $_POST)') && str_contains($admin, 'admin_dns_view()') && str_contains($admin, 'BK_ADMIN_TABS + SYS_ADMIN_TABS + DNS_ADMIN_TABS'), 'admin.php: Rechte ($perm_for → guard_post mit CSRF), Aktion, Ansicht');
t(str_contains((string)file_get_contents($root . '/inc/admin/nav.php'), "'dns' => 'dienste'"), 'Navigation: DNS im Untermenü von „Dienste“ (nicht mehr einzeln im Menü)');
t(throws(fn() => admin_dns_post('dns_do', ['do' => 'check', 'domain' => 'gn.example']), '/Nur RootAdmins/') && !$reqs(), 'ohne RootAdmin-Eintrag: kein Auftrag');
file_put_contents(SV_SUPERUSERS_FILE, "@" . $uname . "\n");
t(sv_is_superuser(), 'RootAdmin aus der (Test-)Liste');

// ---------- Aufträge
$msg = admin_dns_post('dns_do', ['do' => 'rr_add', 'domain' => 'gn.example', 'name' => 'Spiel7.gn.example', 'type' => 'a', 'ttl' => '600', 'value' => ' 192.0.2.7 ']);
$r = $reqs();
t(str_contains($msg, 'Auftrag angenommen') && count($r) === 1 && $r[0]['action'] === 'dns_rr_add' && $r[0]['arg'] === 'gn.example|spiel7|A|600|192.0.2.7' && $r[0]['by'] === $uname, 'Eintrag anlegen → Auftrag dns_rr_add (Name relativ, Typ groß, Wert bereinigt)');
$a = $db->prepare("SELECT level, detail FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? ORDER BY id DESC"); $a->execute([$uname]); $row = $a->fetch(PDO::FETCH_ASSOC);
t($row && $row['level'] === 'security' && str_contains($row['detail'], 'dns_rr_add gn.example|spiel7|A|600|192.0.2.7'), "Audit: Änderung als Sicherheits-Eintrag ($engine)");
$clear();
admin_dns_post('dns_do', ['do' => 'rr_add', 'domain' => 'gn.example', 'name' => '@', 'type' => 'TXT', 'ttl' => '3600', 'value' => '"google-site-verification=PLATZHALTER"']);
t(($reqs()[0]['arg'] ?? '') === 'gn.example|@|TXT|3600|google-site-verification=PLATZHALTER', 'TXT mit Anführungszeichen → ohne');
$clear();
admin_dns_post('dns_do', ['do' => 'rr_edit', 'domain' => 'gn.example', 'name' => 'www', 'type' => 'A', 'old' => '192.0.2.1', 'ttl' => '300', 'value' => '192.0.2.2']);
admin_dns_post('dns_do', ['do' => 'rr_del', 'domain' => 'gn.example', 'name' => '_dmarc', 'type' => 'TXT', 'value' => 'v=DMARC1; p=quarantine']);
$r = $reqs(); $acts = array_column($r, 'arg', 'action');
t(($acts['dns_rr_edit'] ?? '') === 'gn.example|www|A|192.0.2.1|300|192.0.2.2' && ($acts['dns_rr_del'] ?? '') === 'gn.example|_dmarc|TXT|v=DMARC1; p=quarantine', 'Ändern + Löschen → Aufträge');
$clear();
foreach ([
    [['do' => 'rr_add', 'domain' => 'gn.example', 'name' => 'www', 'type' => 'A', 'ttl' => '3600', 'value' => '1.2.3.4; reboot'], '/IPv4/', 'A mit Befehl'],
    [['do' => 'rr_add', 'domain' => 'gn.example', 'name' => '$(id)', 'type' => 'A', 'ttl' => '3600', 'value' => '1.2.3.4'], '/Ungültiger Name/', 'Name mit $(…)'],
    [['do' => 'rr_add', 'domain' => 'gn.example', 'name' => 'x', 'type' => 'PTR', 'ttl' => '3600', 'value' => 'a.'], '/Typ nicht erlaubt/', 'Typ PTR'],
    [['do' => 'rr_add', 'domain' => 'gn.example', 'name' => '@', 'type' => 'NS', 'ttl' => '3600', 'value' => 'ns.x.example.'], '/NS am Hauptnamen/', 'NS am Hauptnamen'],
    [['do' => 'rr_add', 'domain' => 'gn.example', 'name' => 'x', 'type' => 'TXT', 'ttl' => '3600', 'value' => "a\nb"], '/druckbare/', 'TXT mit Zeilenumbruch'],
    [['do' => 'rr_add', 'domain' => 'gn.example', 'name' => 'x', 'type' => 'TXT', 'ttl' => '3600', 'value' => 'a|b'], '/druckbare/', 'TXT mit |'],
    [['do' => 'rr_add', 'domain' => 'gn.example', 'name' => 'x', 'type' => 'A', 'ttl' => '5', 'value' => '192.0.2.1'], '/TTL/', 'TTL zu klein'],
    [['do' => 'rr_add', 'domain' => 'fremd.example', 'name' => 'x', 'type' => 'A', 'ttl' => '3600', 'value' => '192.0.2.1'], '/gibt es auf dem Server nicht/', 'unbekannte Zone'],
    [['do' => 'zone_add', 'domain' => 'gn.example'], '/gibt es schon/', 'Zone doppelt'],
    [['do' => 'zone_add', 'domain' => 'x;id.example'], '/Ungültige Domain/', 'Domain mit ;'],
    [['do' => 'zone_del', 'domain' => 'gn.example', 'confirm' => 'falsch'], '/eintippen/', 'Zone entfernen ohne Bestätigung'],
    [['do' => 'dnssec', 'domain' => 'gn.example', 'op' => 'aus'], '/DS-Eintrag beim Registrar/', 'DNSSEC aus ohne Häkchen'],
    [['do' => 'takeover_on', 'domain' => 'nix.example'], '/Keine Vorschau/', 'Aktivieren ohne Vorschau'],
    [['do' => 'takeover', 'domain' => 'gn.example', 'namen' => 'ok, $(id)'], '/Ungültiger Name/', 'Übernahme mit fremdem Namen'],
    [['do' => 'irgendwas', 'domain' => 'gn.example'], '/Unbekannter Auftrag/', 'unbekannter Auftrag'],
] as [$in, $rx, $what]) t(throws(fn() => admin_dns_post('dns_do', $in), $rx) && !$reqs(), "abgelehnt, kein Auftrag: $what");
$a = $db->prepare("SELECT COUNT(*) FROM audit_log WHERE action = 'DNS: Auftrag abgelehnt' AND username = ?"); $a->execute([$uname]);
t((int)$a->fetchColumn() >= 10, "Audit: abgelehnte DNS-Aufträge protokolliert ($engine)");
admin_dns_post('dns_do', ['do' => 'zone_del', 'domain' => 'sylvan.example', 'confirm' => 'Sylvan.Example']);
admin_dns_post('dns_do', ['do' => 'dnssec', 'domain' => 'gn.example', 'op' => 'aus', 'ds_removed' => '1']);
admin_dns_post('dns_do', ['do' => 'takeover', 'domain' => 'take.example', 'namen' => 'Spiel7, _minecraft._tcp.spiel7.take.example']);
admin_dns_post('dns_do', ['do' => 'takeover_on', 'domain' => 'take.example']);
admin_dns_post('dns_do', ['do' => 'zone_add', 'domain' => 'neu.example', 'vorlage' => 'leer']);
admin_dns_post('dns_do', ['do' => 'check', 'domain' => 'gn.example']);
$acts = array_column($reqs(), 'arg', 'action');
t(($acts['dns_zone_del'] ?? '') === 'sylvan.example' && ($acts['dns_dnssec'] ?? '') === 'gn.example aus' && ($acts['dns_takeover'] ?? '') === 'take.example spiel7,_minecraft._tcp.spiel7'
  && ($acts['dns_takeover_on'] ?? '') === 'take.example' && ($acts['dns_zone_add'] ?? '') === 'neu.example leer' && ($acts['dns_check'] ?? '') === 'gn.example', 'Zone, DNSSEC, Übernahme, Prüfen → Aufträge');
foreach ($reqs() as $q) t(sv_arg_ok($q['action'], $q['arg']), 'abgelegter Auftrag besteht die Agent-Form: ' . $q['action']);
$clear();

// ---------- Externe Sekundär-Nameserver
$clear();
$m = admin_dns_post('dns_do', ['do' => 'ext_add', 'ns' => 'NS1.Hoster.Example.', 'ips' => '192.0.2.53 2001:DB8:0::53', 'xfr' => '192.0.2.54', 'tsig' => 'tsig']);
t(str_contains($m, 'Auftrag angenommen') && ($reqs()[0]['action'] ?? '') === 'dns_ext_add' && ($reqs()[0]['arg'] ?? '') === 'ns1.hoster.example 192.0.2.53,2001:db8::53 tsig 192.0.2.54', 'extern eintragen → dns_ext_add (Name klein, Adressen vereinheitlicht, Transfer-IP)');
t(sv_arg_ok('dns_ext_add', $reqs()[0]['arg'] ?? ''), 'abgelegter Auftrag besteht die Agent-Form: dns_ext_add');
$clear();
admin_dns_post('dns_do', ['do' => 'ext_add', 'ns' => 'ns3.hoster.example', 'ips' => '198.51.100.7', 'xfr' => '198.51.100.7', 'tsig' => 'ohne', 'ohne_ok' => '1']);
t(($reqs()[0]['arg'] ?? '') === 'ns3.hoster.example 198.51.100.7 ohne', 'ohne TSIG (bestätigt), Transfer = Adressen → ohne viertes Feld');
$clear();
admin_dns_post('dns_do', ['do' => 'ext_del', 'ns' => 'ns2.hoster.example', 'confirm' => 'NS2.hoster.example']);
t(($reqs()[0]['action'] ?? '') === 'dns_ext_del' && ($reqs()[0]['arg'] ?? '') === 'ns2.hoster.example', 'extern entfernen → dns_ext_del');
$clear();
foreach ([
    [['do' => 'ext_add', 'ns' => 'x;id', 'ips' => '192.0.2.1'], '/Ungültiger Name/', 'Name mit ;'],
    [['do' => 'ext_add', 'ns' => 'ns1.gn.example', 'ips' => '192.0.2.1'], '/eigener Nameserver/', 'eigener Name'],
    [['do' => 'ext_add', 'ns' => 'ns5.hoster.example', 'ips' => '192.0.2.1;reboot'], '/Adressen/', 'Adresse mit Befehl'],
    [['do' => 'ext_add', 'ns' => 'ns5.hoster.example', 'ips' => '10.0.0.0/8'], '/Adressen/', 'Netz statt Adresse'],
    [['do' => 'ext_add', 'ns' => 'ns5.hoster.example', 'ips' => '0.0.0.0'], '/Adressen/', '0.0.0.0'],
    [['do' => 'ext_add', 'ns' => 'ns5.hoster.example', 'ips' => '1.1.1.1,2.2.2.2,3.3.3.3,4.4.4.4,5.5.5.5'], '/Adressen/', 'mehr als 4 Adressen'],
    [['do' => 'ext_add', 'ns' => 'ns5.hoster.example', 'ips' => '192.0.2.1', 'xfr' => '$(id)'], '/Transfer-Adressen/', 'Transfer-Adresse mit Befehl'],
    [['do' => 'ext_add', 'ns' => 'ns5.hoster.example', 'ips' => '192.0.2.1', 'tsig' => 'vielleicht'], '/TSIG/', 'unbekannter Schutz'],
    [['do' => 'ext_add', 'ns' => 'ns5.hoster.example', 'ips' => '192.0.2.1', 'tsig' => 'ohne'], '/Häkchen/', 'ohne TSIG ohne Bestätigung'],
    [['do' => 'ext_del', 'ns' => 'ns9.hoster.example', 'confirm' => 'ns9.hoster.example'], '/nicht als externer/', 'unbekannten entfernen'],
    [['do' => 'ext_del', 'ns' => 'ns1.hoster.example', 'confirm' => 'falsch'], '/eintippen/', 'entfernen ohne Bestätigung'],
] as [$in, $rx, $what]) t(throws(fn() => admin_dns_post('dns_do', $in), $rx) && !$reqs(), "extern abgelehnt, kein Auftrag: $what");

// ---------- Upload einer Zonendatei
file_put_contents($tmp . '/up/z.txt', "\$ORIGIN imp.example.\n@ IN A 192.0.2.80\n");
$_FILES = ['zone' => ['name' => 'z.txt', 'tmp_name' => $tmp . '/up/z.txt', 'size' => filesize($tmp . '/up/z.txt'), 'error' => UPLOAD_ERR_OK]];
$m = admin_dns_post('dns_upload', ['domain' => 'imp.example']);
$r = $reqs(); $files = glob(SV_DIR . '/requests/dnsimport-*.zone');
t(str_contains($m, 'Auftrag angenommen') && count($r) === 1 && $r[0]['action'] === 'dns_import' && count($files) === 1 && preg_match('/^imp\.example ([0-9a-f]{16})$/', $r[0]['arg'], $mm) && basename($files[0]) === 'dnsimport-' . $mm[1] . '.zone',
  'Upload → requests/dnsimport-ID.zone + Auftrag dns_import');
t(substr(sprintf('%o', fileperms($files[0])), -4) === '0640', 'hochgeladene Datei 0640');
$clear();
file_put_contents($tmp . '/up/bin.txt', "a\0b");
$_FILES = ['zone' => ['name' => 'bin.txt', 'tmp_name' => $tmp . '/up/bin.txt', 'size' => 3, 'error' => UPLOAD_ERR_OK]];
t(throws(fn() => admin_dns_post('dns_upload', ['domain' => 'imp.example']), '/Keine Text-Zonendatei/') && !glob(SV_DIR . '/requests/*'), 'Upload: Binärdatei abgelehnt');
$_FILES = ['zone' => ['name' => 'p', 'tmp_name' => '/etc/passwd', 'size' => 100, 'error' => UPLOAD_ERR_OK]];
t(throws(fn() => admin_dns_post('dns_upload', ['domain' => 'imp.example']), '/Keine Datei/') && !glob(SV_DIR . '/requests/*'), 'Upload: nur echte Uploads (keine Server-Dateien)');
file_put_contents($tmp . '/up/big.txt', str_repeat("; x\n", 70000));
$_FILES = ['zone' => ['name' => 'big.txt', 'tmp_name' => $tmp . '/up/big.txt', 'size' => filesize($tmp . '/up/big.txt'), 'error' => UPLOAD_ERR_OK]];
t(throws(fn() => admin_dns_post('dns_upload', ['domain' => 'imp.example']), '/256 KB/'), 'Upload: höchstens 256 KB');
$_FILES = [];

// ---------- 🎮 Spiel-Adresse ohne Port (SRV-Helfer)
foreach ([['dns_spiel_add', 'mc.gn.example minecraft node2 25565 0 5 cname'], ['dns_spiel_add', 'ts.gn.example ts3 host.anbieter.example. 9987 10 20 ohne'], ['dns_spiel_add', 'gn.example mumble @ 64738 0 5 ohne'],
          ['dns_spiel_check', 'mc.gn.example minecraft']] as [$a, $x]) t(sv_arg_ok($a, $x), "gültig: $a $x");
foreach ([['dns_spiel_add', 'mc.gn.example bedrock node2 19132 0 5 cname'], ['dns_spiel_add', 'mc.gn.example valheim node2 2456 0 5 cname'], ['dns_spiel_add', 'mc.gn.example minecraft node2 0 0 5 cname'],
          ['dns_spiel_add', 'mc.gn.example minecraft node2 70000 0 5 cname'], ['dns_spiel_add', 'mc.gn.example minecraft node2 25565 0 5'], ['dns_spiel_add', 'mc.gn.example minecraft node2;id 25565 0 5 cname'],
          ['dns_spiel_add', 'mc.gn.example minecraft node2 25565 0 5 ja'], ['dns_spiel_add', '_mc.gn.example minecraft node2 25565 0 5 cname'], ['dns_spiel_add', 'mc.gn.example minecraft node2 25565 99999 5 cname'],
          ['dns_spiel_add', 'MC.gn.example minecraft node2 25565 0 5 cname'], ['dns_spiel_check', 'mc.gn.example minecraft x'], ['dns_spiel_check', 'mc.gn.example ts3;id']] as [$a, $x]) t(!sv_arg_ok($a, $x), "abgelehnt: $a $x");
t(sv_superuser_only('dns_spiel_add', 'x') && !sv_superuser_only('dns_spiel_check', 'x') && in_array('dns_spiel_check', SV_DNS_ACTIONS, true), 'Spiel-Adresse anlegen nur RootAdmins, Prüfen auch für normale Admins (mit Code)');
t((bool)preg_match("/^SUPERUSER_ONLY = \{[^}]*'dns_spiel_add'/ms", $agentSrc) && !preg_match("/^SUPERUSER_ONLY = \{[^}]*'dns_spiel_check'/ms", $agentSrc), 'Agent hat dieselbe Rechte-Aufteilung');
t((bool)preg_match("/DNS_SPIEL = \('minecraft', 'ts3', 'mumble'\)/", $agentSrc) && array_keys(DNS_SPIEL) === ['minecraft', 'ts3', 'mumble'], 'Dienste-Liste im Agent und hier gleich');
t(array_column(DNS_SPIEL, 'srv') === ['_minecraft._tcp', '_ts3._udp', '_mumble._tcp'] && array_column(DNS_SPIEL, 'base') === ['mc', 'ts', 'mumble'], 'Vorgaben je Spiel: SRV-Name und Standardname');
$sz = ['name' => 'gn.example', 'records' => [
    ['name' => 'node2', 'ttl' => 3600, 'type' => 'A', 'value' => '192.0.2.60'], ['name' => 'cn', 'ttl' => 3600, 'type' => 'CNAME', 'value' => 'node2'], ['name' => 'voice', 'ttl' => 3600, 'type' => 'A', 'value' => '192.0.2.61'],
    ['name' => '_minecraft._tcp.mc', 'ttl' => 3600, 'type' => 'SRV', 'value' => '0 5 25565 node2'], ['name' => 'mc', 'ttl' => 3600, 'type' => 'CNAME', 'value' => 'node2'],
    ['name' => '_ts3._udp.ts', 'ttl' => 3600, 'type' => 'SRV', 'value' => '0 5 9987 node2.gn.example.']]];
set_setting('dns_spiel_ziel', '');
$p = dns_spiel_plan(['records' => []], 'gn.example', ['dienst' => 'minecraft']);
t(str_contains($p['err'], 'Standard-Ziel'), 'Plan: ohne bekanntes Ziel → einmal nachfragen');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'cname' => '1']);
t($p['err'] === '' && $p['fq'] === 'mc2.gn.example' && $p['arg'] === 'mc2.gn.example minecraft node2 25565 0 5 cname' && $p['target_full'] === 'node2.gn.example', 'Plan: nur Spiel → Name mc belegt → mc2, Ziel node2 erkannt, Standardport, 0 5, CNAME');
t(sv_arg_ok('dns_spiel_add', $p['arg']), 'Plan-Argument besteht die Agent-Form');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'ts3', 'port' => '9988']);
t($p['err'] === '' && $p['fq'] === 'ts2.gn.example' && !$p['cname'] && str_ends_with($p['arg'], '9988 0 5 ohne'), 'Plan: ts belegt → ts2; Häkchen aus → kein CNAME');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'mumble', 'cname' => '1']);
t($p['err'] === '' && $p['fq'] === 'mumble.gn.example' && $p['cname'] && $p['arg'] === 'mumble.gn.example mumble node2 64738 0 5 cname', 'Plan: Mumble → mumble, Port 64738');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'name' => 'mc', 'port' => '25570']);
t(str_contains($p['err'], 'Konflikt') && str_contains($p['err'], '0 5 25565 node2'), 'Plan: anderer SRV am Namen → Konflikt, kein Überschreiben');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'name' => 'mc.gn.example']);
t(str_contains($p['err'], 'gibt es schon'), 'Plan: gleicher Eintrag → „gibt es schon“');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'name' => 'voice', 'cname' => '1']);
t($p['err'] === '' && !$p['cname'] && str_contains(implode(' ', $p['notes']), 'kein CNAME angelegt'), 'Plan: Name hat schon einen A-Eintrag → kein CNAME daneben (Hinweis)');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'name' => 'x1', 'ziel' => 'cn']);
t(str_contains($p['err'], 'CNAME') && str_contains($p['err'], 'RFC 2782'), 'Plan: Ziel ist ein CNAME → abgelehnt');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'name' => 'x2', 'ziel' => 'host.anbieter.example']);
t(str_contains($p['err'], 'Ungültiges Ziel'), 'Plan: Name außerhalb der Zone ohne Punkt am Ende → abgelehnt');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'name' => 'x3', 'ziel' => 'Host.Anbieter.example.', 'cname' => '1']);
t($p['err'] === '' && $p['arg'] === 'x3.gn.example minecraft host.anbieter.example. 25565 0 5 cname' && $p['target_full'] === 'host.anbieter.example', 'Plan: Ziel außerhalb der Zone mit Punkt');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'name' => 'x4', 'ziel' => 'node2.gn.example']);
t($p['err'] === '' && str_contains($p['arg'], ' node2 25565 '), 'Plan: Ziel als voller Name in der Zone → relativ');
$p = dns_spiel_plan($sz, 'gn.example', ['dienst' => 'minecraft', 'name' => 'x5', 'ziel' => 'nirgends']);
t($p['err'] === '' && str_contains(implode(' ', $p['notes']), 'keinen A/AAAA'), 'Plan: Ziel ohne A/AAAA → Hinweis');
foreach ([[['dienst' => 'bedrock'], 'kein SRV'], [['dienst' => 'valheim'], 'Unbekannter Dienst'], [['dienst' => 'minecraft', 'port' => '0'], 'Port'], [['dienst' => 'minecraft', 'port' => '70000'], 'Port'],
          [['dienst' => 'minecraft', 'port' => '25a'], 'Port'], [['dienst' => 'minecraft', 'name' => '_x'], 'Ungültiger Name'], [['dienst' => 'minecraft', 'name' => 'a;b'], 'Ungültiger Name'], [['dienst' => 'minecraft', 'name' => '*'], 'Ungültiger Name'],
          [['dienst' => 'minecraft', 'name' => 'y', 'prio' => '70000'], 'Priorität'], [['dienst' => 'minecraft', 'name' => 'y', 'gewicht' => 'x'], 'Priorität'], [['dienst' => 'minecraft', 'name' => 'y', 'ziel' => '$(id)'], 'Ungültiges Ziel']] as [$in, $why])
    t(str_contains(dns_spiel_plan($sz, 'gn.example', $in)['err'], $why), 'Plan abgelehnt: ' . json_encode($in));
t(array_column(dns_spiel_list($sz, 'gn.example'), 'fq') === ['mc.gn.example', 'ts.gn.example'] && dns_spiel_list($sz, 'gn.example')[1]['target_full'] === 'node2.gn.example' && dns_spiel_list($sz, 'gn.example')[0]['port'] === 25565, 'Liste: Spiel-Adressen in Klartext (Name, Ziel, Port)');
$writeStatus(array_merge($dns, ['zones' => [array_merge($dns['zones'][0], ['records' => $sz['records']]), $dns['zones'][1]]]));
file_put_contents(SV_SUPERUSERS_FILE, "@" . $uname . "\n");
$clear();
$m = admin_dns_post('dns_do', ['do' => 'spiel_add', 'domain' => 'gn.example', 'dienst' => 'minecraft', 'cname' => '1']);
$r = $reqs();
t(str_contains($m, 'Auftrag angenommen') && str_contains($m, 'Spieler verbinden sich mit mc2.gn.example') && count($r) === 1 && $r[0]['action'] === 'dns_spiel_add' && $r[0]['arg'] === 'mc2.gn.example minecraft node2 25565 0 5 cname', 'Auftrag: nur Spiel → dns_spiel_add mit Vorgaben');
$a = $db->prepare("SELECT level, detail FROM audit_log WHERE action = 'Server: Auftrag' AND username = ? ORDER BY id DESC"); $a->execute([$uname]); $row = $a->fetch(PDO::FETCH_ASSOC);
t($row && $row['level'] === 'security' && str_contains($row['detail'], 'dns_spiel_add mc2.gn.example'), "Audit: Spiel-Adresse als Sicherheits-Eintrag ($engine)");
$clear();
foreach ([[['dienst' => 'minecraft', 'name' => 'mc', 'port' => '25570'], '/Konflikt/'], [['dienst' => 'bedrock'], '/kein SRV/'], [['dienst' => 'minecraft', 'port' => '0'], '/Port/'], [['dienst' => 'minecraft', 'ziel' => 'cn', 'name' => 'q'], '/CNAME/']] as [$in, $rx])
    t(throws(fn() => admin_dns_post('dns_do', ['do' => 'spiel_add', 'domain' => 'gn.example'] + $in), $rx) && !$reqs(), 'abgelehnt, kein Auftrag: Spiel ' . json_encode($in));
t(throws(fn() => admin_dns_post('dns_do', ['do' => 'spiel_add', 'domain' => 'fremd.example', 'dienst' => 'minecraft']), '/gibt es auf dem Server nicht/') && !$reqs(), 'abgelehnt: unbekannte Zone');
admin_dns_post('dns_do', ['do' => 'spiel_check', 'domain' => 'gn.example', 'dienst' => 'ts3', 'name' => 'ts']);
t(($reqs()[0]['action'] ?? '') === 'dns_spiel_check' && ($reqs()[0]['arg'] ?? '') === 'ts.gn.example ts3' && sv_arg_ok('dns_spiel_check', $reqs()[0]['arg']), 'Prüfen → dns_spiel_check');
$clear();
t(throws(fn() => admin_dns_post('dns_do', ['do' => 'spiel_check', 'domain' => 'gn.example', 'dienst' => 'ts3', 'name' => 'a;b']), '/Ungültiger Name/') && !$reqs(), 'Prüfen: ungültiger Name abgelehnt');
$m = admin_dns_post('dns_do', ['do' => 'spiel_ziel', 'domain' => 'gn.example', 'ziel' => 'Node.GN.example']);
t(setting('dns_spiel_ziel') === 'node.gn.example.' && str_contains($m, 'node.gn.example') && !$reqs(), 'Standard-Ziel gespeichert (voller Name, kein Agent-Auftrag)');
t(dns_spiel_default_target($sz['records'], 'sylvan.example') === 'node.gn.example.' && dns_spiel_default_target($sz['records'], 'gn.example') === 'node', 'Standard-Ziel: gespeichert gilt für jede Zone, in der eigenen Zone relativ');
t(throws(fn() => admin_dns_post('dns_do', ['do' => 'spiel_ziel', 'domain' => 'gn.example', 'ziel' => 'a b;']), '/Ungültiges Ziel/'), 'Standard-Ziel: ungültig abgelehnt');
set_setting('dns_spiel_ziel', '');
$_GET['zone'] = 'gn.example';
ob_start(); admin_dns_view(); $hs = (string)ob_get_clean();
t(str_contains($hs, 'Spiel-Adresse ohne Port') && str_contains($hs, 'Spieler verbinden sich mit <code>mc2.gn.example</code>') && str_contains($hs, 'Spieler verbinden sich mit <code>ts2.gn.example</code>') && str_contains($hs, 'name="do" value="spiel_add"'), 'Ansicht: Karte mit Adresse vor dem Speichern, Formular je Spiel');
t(str_contains($hs, 'Bedrock') && str_contains($hs, 'kein SRV') && str_contains($hs, 'Valheim'), 'Ansicht: Hinweis, dass Bedrock/Steam-Spiele kein SRV können');
t(str_contains($hs, '<summary>Erweitert</summary>') && str_contains($hs, 'name="prio"') && str_contains($hs, 'name="gewicht"') && str_contains($hs, 'name="cname" value="1" checked'), 'Ansicht: „Erweitert“ mit Name, Ziel, Priorität/Gewicht, CNAME (Vorgabe an)');
t(str_contains($hs, '<code>mc.gn.example</code></td><td class="dns-v"><code>node2.gn.example:25565</code></td><td>Minecraft Java') && str_contains($hs, 'name="do" value="spiel_check"') && str_contains($hs, 'name="do" value="rr_del"'), 'Ansicht: Liste „mc.gn.example → node2.gn.example:25565 (Minecraft)“ mit Prüfen und Löschen (vorhandener Löschweg)');
t(substr_count($hs, 'btn-gold') === 1 && !preg_match('/<script\b/i', $hs) && !str_contains($hs, 'name="otp"'), 'Ansicht: eine hervorgehobene Aktion, keine Inline-Skripte');
$writeStatus(array_merge($dns, ['zones' => [array_merge($dns['zones'][0], ['records' => []])]]));
ob_start(); admin_dns_view(); $hs2 = (string)ob_get_clean();
t(str_contains($hs2, 'Noch kein Ziel bekannt') && str_contains($hs2, 'name="do" value="spiel_ziel"'), 'Ansicht: ohne bekanntes Ziel einmal nachfragen');
file_put_contents(SV_SUPERUSERS_FILE, "@jemand-anderes\n");
t(throws(fn() => admin_dns_post('dns_do', ['do' => 'spiel_add', 'domain' => 'gn.example', 'dienst' => 'minecraft']), '/Nur RootAdmins/') && throws(fn() => admin_dns_post('dns_do', ['do' => 'spiel_ziel', 'domain' => 'gn.example', 'ziel' => 'node2']), '/Nur RootAdmins/') && !$reqs(), 'ohne RootAdmin: kein Auftrag, kein Ziel');
ob_start(); admin_dns_view(); $hs3 = (string)ob_get_clean();
t(!str_contains($hs3, 'name="do" value="spiel_add"') && str_contains($hs3, 'Spiel-Adresse ohne Port'), 'Ansicht ohne RootAdmin: nur lesen');
file_put_contents(SV_SUPERUSERS_FILE, "@" . $uname . "\n");
$writeStatus($dns); $clear();

// ---------- Ansicht: kein Geheimnis, kein ungeprüftes HTML, Raster, eine hervorgehobene Aktion
$_GET['zone'] = 'gn.example';
ob_start(); admin_dns_view(); $h = (string)ob_get_clean();
t(!str_contains($h, $SECRET), 'Ansicht: TSIG-Schlüssel erscheint nie (auch wenn er im Status stünde)');
t(!str_contains($h, '<script>alert(1)</script>') && str_contains($h, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'Ansicht: Werte maskiert (kein HTML aus Einträgen)');
t(str_contains($h, 'gna-grid nx-masonry') && preg_match_all('/class="panel sz-(s|m|l|xl)"/', $h) >= 7 && !preg_match('/class="panel"(?! )/', str_replace('<div class="panel"><div class="panel-title"><span>// Bestätigung', '', $h)), 'Ansicht: 4-Spalten-Raster, jede Karte mit sz-*');
t(substr_count($h, 'btn-gold') === 1, 'Ansicht: eine hervorgehobene Aktion');
t(str_contains($h, '2026120503') && preg_match('/sv-warn[^<>]*>(?:<[^<>]*>)*[^<>]*2026120400/', $h) === 1 && str_contains($h, 'gn.example. DS 4242 13 2 abab') && str_contains($h, '1. Nameserver umstellen'), 'Ansicht: Serial ns1/ns2 (ungleich markiert), DS-Eintrag, Registrar-Schritte');
t(str_contains($h, 'Vorschau take.example') && str_contains($h, 'Platzhalter <code>*</code> erkannt'), 'Ansicht: Übernahme-Vorschau');
t(str_contains($h, 'name="ds_removed"') && str_contains($h, 'name="confirm"') && str_contains($h, 'enctype="multipart/form-data"'), 'Ansicht: DNSSEC-aus mit Häkchen, Entfernen mit Bestätigung, Upload-Formular');
t(!preg_match('/<script\b/i', $h), 'Ansicht: keine Inline-Skripte');
t(str_contains($h, 'Externe Sekundär-Nameserver') && str_contains($h, 'ns1.hoster.example') && str_contains($h, '192.0.2.53 2001:db8::53') && str_contains($h, '<td>TSIG</td>') && str_contains($h, '</svg> nur IP</span>')
  && str_contains($h, 'name="do" value="ext_add"') && str_contains($h, 'name="ohne_ok"') && str_contains($h, 'name="do" value="ext_del"'), 'Ansicht: externe Nameserver mit Schutz, Eintragen/Entfernen');
t(str_contains($h, '2026120502 (nicht synchron)') && str_contains($h, 'lehnt ab (REFUSED)') && str_contains($h, 'Schlüsseldatei für den Anbieter liegt noch auf dem Server'), 'Ansicht: Serial-Stand der externen je Zone, Hinweis auf die Schlüsseldatei');
t(str_contains($h, '<code>ns1.hoster.example.</code> (automatisch)') && str_contains($h, 'ns1.gn.example · ns2.gn.example · ns1.hoster.example · ns2.hoster.example'), 'Ansicht: NS-Satz in Einträgen und Übersicht');
t(!str_contains($h, '<b>böse</b>') && !str_contains($h, '&lt;b&gt;böse'), 'Ansicht: ungültige Einträge aus dem Status werden verworfen');
t(!str_contains($h, 'name="otp"'), 'Ansicht: ohne Server-Code-Pflicht kein Code-Feld');
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => true, 'dns' => $dns]));
ob_start(); admin_dns_view(); $h2 = (string)ob_get_clean();
t(!str_contains($h2, 'name="otp"'), 'Ansicht: RootAdmin sehen kein Server-Code-Feld, auch wenn der Agent einen Code kennt (Regel 2026-12-05)');
t(in_array('dns_rr_add', SV_SUPERUSER_ONLY, true) && in_array('dns_zone_del', SV_SUPERUSER_ONLY, true) && !in_array('dns_check', SV_SUPERUSER_ONLY, true), 'DNS ändern nur RootAdmins, Prüfen auch für normale Admins (mit Code)');
$writeStatus($dns);
file_put_contents(SV_SUPERUSERS_FILE, "@jemand-anderes\n");
ob_start(); admin_dns_view(); $h3 = (string)ob_get_clean();
t(!str_contains($h3, 'name="action" value="dns_do"') && str_contains($h3, 'Nur RootAdmins'), 'Ansicht ohne RootAdmin: nur lesen');
$writeStatus(['role' => 'primaer'] + array_diff_key($dns, ['zones' => 1, 'previews' => 1]));
ob_start(); admin_dns_view(); $h4 = (string)ob_get_clean();
t(str_contains($h4, 'Zonen') && !str_contains($h4, 'Einträge ·'), 'Ansicht ohne Zonen');
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time()]));
ob_start(); admin_dns_view(); $h5 = (string)ob_get_clean();
t(str_contains($h5, 'nicht eingerichtet') && str_contains($h5, 'ghostnode dns install'), 'Ansicht: nicht eingerichtet → Anleitung');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
