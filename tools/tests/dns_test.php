<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → 🌐 DNS (inc/admin/dns_tab.php + Aufträge über inc/admin/server_tab.php).
 * Nur Platzhalter: Agent-Ordner, Status und Superuser-Liste liegen in einem Wegwerf-Ordner (SV_DIR / SV_SUPERUSERS_FILE), keine echten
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
    'zones' => [
        ['domain' => 'gn.example', 'serial' => '2026120503', 'serial_ns2' => '2026120503', 'dnssec' => true, 'ds' => ['gn.example. DS 4242 13 2 abab'],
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
          ['dns_rr_del', 'gn.example|www|A|'], ['dns_rr_edit', 'gn.example|www|A|192.0.2.1|300|192.0.2.2']] as [$a, $x]) t(sv_arg_ok($a, $x), "gültig: $a $x");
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

// ---------- Konto, Rechte, Superuser
$pw = 'Test-Passwort-123!';
$uname = 'dnsadm' . bin2hex(random_bytes(3));
$uid = auth_create($uname, $pw, 1, 'DNS-Admin');
$x = user_load($uid);
$_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)];
t(current_user(true) !== null, 'Test-Admin angemeldet');
t(DNS_ADMIN_TABS['dns'][2] === 'system.manage' && DNS_ADMIN_ACTIONS['dns_do'] === 'system.manage' && DNS_ADMIN_ACTIONS['dns_upload'] === 'system.manage', 'Recht: system.manage für Bereich und Aktionen');
$admin = (string)file_get_contents($root . '/admin.php');
t(str_contains($admin, '+ DNS_ADMIN_ACTIONS + BK_ADMIN_ACTIONS;') && str_contains($admin, 'admin_dns_post($act, $_POST)') && str_contains($admin, 'admin_dns_view()') && str_contains($admin, 'BK_ADMIN_TABS + DNS_ADMIN_TABS'), 'admin.php: Rechte ($perm_for → guard_post mit CSRF), Aktion, Ansicht');
t(str_contains((string)file_get_contents($root . '/inc/admin/nav.php'), "'backup', 'dns', 'database'"), 'Navigation: unter „Server & Dienste“');
t(throws(fn() => admin_dns_post('dns_do', ['do' => 'check', 'domain' => 'gn.example']), '/Nur Superuser/') && !$reqs(), 'ohne Superuser-Eintrag: kein Auftrag');
file_put_contents(SV_SUPERUSERS_FILE, "@" . $uname . "\n");
t(sv_is_superuser(), 'Superuser aus der (Test-)Liste');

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

// ---------- Ansicht: kein Geheimnis, kein ungeprüftes HTML, Raster, eine hervorgehobene Aktion
$_GET['zone'] = 'gn.example';
ob_start(); admin_dns_view(); $h = (string)ob_get_clean();
t(!str_contains($h, $SECRET), 'Ansicht: TSIG-Schlüssel erscheint nie (auch wenn er im Status stünde)');
t(!str_contains($h, '<script>alert(1)</script>') && str_contains($h, '&lt;script&gt;alert(1)&lt;/script&gt;'), 'Ansicht: Werte maskiert (kein HTML aus Einträgen)');
t(str_contains($h, 'gna-grid nx-masonry') && preg_match_all('/class="panel sz-(s|m|l|xl)"/', $h) >= 7 && !preg_match('/class="panel"(?! )/', str_replace('<div class="panel"><div class="panel-title"><span>// Bestätigung', '', $h)), 'Ansicht: 4-Spalten-Raster, jede Karte mit sz-*');
t(substr_count($h, 'btn-gold') === 1, 'Ansicht: eine hervorgehobene Aktion');
t(str_contains($h, '2026120503') && str_contains($h, '⚠ 2026120400') && str_contains($h, 'gn.example. DS 4242 13 2 abab') && str_contains($h, '1. Nameserver umstellen'), 'Ansicht: Serial ns1/ns2 (ungleich markiert), DS-Eintrag, Registrar-Schritte');
t(str_contains($h, 'Vorschau take.example') && str_contains($h, 'Platzhalter <code>*</code> erkannt'), 'Ansicht: Übernahme-Vorschau');
t(str_contains($h, 'name="ds_removed"') && str_contains($h, 'name="confirm"') && str_contains($h, 'enctype="multipart/form-data"'), 'Ansicht: DNSSEC-aus mit Häkchen, Entfernen mit Bestätigung, Upload-Formular');
t(!preg_match('/<script\b/i', $h), 'Ansicht: keine Inline-Skripte');
t(!str_contains($h, 'name="otp"'), 'Ansicht: ohne Server-Code-Pflicht kein Code-Feld');
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => true, 'dns' => $dns]));
ob_start(); admin_dns_view(); $h2 = (string)ob_get_clean();
t(!str_contains($h2, 'name="otp"'), 'Ansicht: Superuser sehen kein Server-Code-Feld, auch wenn der Agent einen Code kennt (Regel 2026-12-05)');
t(in_array('dns_rr_add', SV_SUPERUSER_ONLY, true) && in_array('dns_zone_del', SV_SUPERUSER_ONLY, true) && !in_array('dns_check', SV_SUPERUSER_ONLY, true), 'DNS ändern nur Superuser, Prüfen auch für normale Admins (mit Code)');
$writeStatus($dns);
file_put_contents(SV_SUPERUSERS_FILE, "@jemand-anderes\n");
ob_start(); admin_dns_view(); $h3 = (string)ob_get_clean();
t(!str_contains($h3, 'name="action" value="dns_do"') && str_contains($h3, 'Nur Superuser'), 'Ansicht ohne Superuser: nur lesen');
$writeStatus(['role' => 'primaer'] + array_diff_key($dns, ['zones' => 1, 'previews' => 1]));
ob_start(); admin_dns_view(); $h4 = (string)ob_get_clean();
t(str_contains($h4, 'Zonen') && !str_contains($h4, 'Einträge ·'), 'Ansicht ohne Zonen');
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time()]));
ob_start(); admin_dns_view(); $h5 = (string)ob_get_clean();
t(str_contains($h5, 'nicht eingerichtet') && str_contains($h5, 'ghostnode dns install'), 'Ansicht: nicht eingerichtet → Anleitung');

echo "\n$n Tests, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
