<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 📺 GhostLive (Webseite): Rechte (nur einzeln, 2FA), Sendefenster, Schlüssel nur einmal und nirgends gespeichert, Sperre/Löschung/
 * Sitzungen/Rechteentzug/Wartung/Lockdown/Not-Stopp, Melden (auch Gäste, gedrosselt, ohne IP), Menü nur mit Dienst, Seite live.php über
 * einen Test-Server. Owncast und der root-Wächter sind Attrappen (Laufordner, kein Netz).
 *   php tools/tests/ghostlive_test.php   ·   php tools/ci/my.php tools/tests/ghostlive_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnglv-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
mkdir($tmp . '/run/web', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_LOCKDOWN_FILE', $tmp . '/lockdown.json');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$PW = 'Verwaltungs-Passwort-nur-Test-0123456789';
file_put_contents($tmp . '/ghostlive.env', "GLIVE_URL='https://live.example.org'\nGLIVE_LOCAL='http://127.0.0.1:18160'\nGLIVE_ADMIN_PASSWORD='$PW'\n");
file_put_contents($tmp . '/run/modul', "2\n");   // der root-Teil meldet seinen Stand
foreach (['GN_LIVE_ENV' => "$tmp/ghostlive.env", 'GN_LIVE_RUN' => "$tmp/run", 'GN_LIVE_BIN' => "$tmp/owncast", 'GN_LIVE_AUS' => "$tmp/ghostlive.aus"] as $k => $v) putenv("$k=$v");
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/sitenav.php';
require $root . '/inc/modules/ghostlive.php';
require $root . '/inc/admin/ghostlive_tab.php';
require_once $root . '/inc/modules/bans.php';
require_once $root . '/inc/modules/automod.php';
require_once $root . '/inc/modules/landing.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp . '/data'); ob_start();
$log = $tmp . '/php.log'; ini_set('error_log', $log); ini_set('log_errors', '1');
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $d . '/' . $f; is_dir($p) && !is_link($p) ? rmrf($p) : @unlink($p); } @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'Fehler'; } }

$HTTP = []; $ON = false;
$GLOBALS['__glive_http'] = function (string $method, string $url, array $headers, string $body) use (&$HTTP, &$ON): array {
    $HTTP[] = [$method, $url, $headers, $body];
    if (str_ends_with($url, '/api/status')) return [200, json_encode(['online' => $ON])];
    return [200, '{}'];
};
/** der root-Wächter als Attrappe: Wunsch lesen, wie er öffnen/schließen */
$server = function (string $answer = 'offen') use ($tmp): string {
    $f = "$tmp/run/web/soll";
    if (!is_file($f)) return '';
    [$what, $id, $until] = explode(' ', trim(file_get_contents($f)));
    unlink($f);
    @unlink("$tmp/run/offen"); @unlink("$tmp/run/web-id");
    if ($what === 'auf' && $answer === 'offen') { file_put_contents("$tmp/run/web-id", "$id\n"); file_put_contents("$tmp/run/offen", "$until\n"); }
    file_put_contents("$tmp/run/web-ergebnis", "$id " . ($what === 'auf' ? $answer : 'zu') . "\n");
    return "$what $id $until";
};

$db = site_db();
if (auth_owner_id() === 0) auth_create('glowner', 'Test-Passwort-123!', 1, 'Olga');
$O = auth_owner_id();
$mkrole = function (string $name, array $perms) use ($db): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
    return $r;
};
$tag = bin2hex(random_bytes(3));
$memRole = $mkrole('GlMem' . $tag, ['media.browse']);
$user = fn(string $name, int $role = 0) => auth_create(strtolower($name) . $tag, 'Test-Passwort-123!', $role ?: $memRole, $name);
$A = $user('Anna'); $B = $user('Bert'); $M = $user('Mona', $mkrole('GlMod' . $tag, ['admin.access', 'live.moderate']));
$R = $user('Root'); file_put_contents("$tmp/superusers", "root$tag\n");
$ADM = $user('Admin', (int)$db->query("SELECT id FROM roles WHERE is_system = 1 AND slug <> 'superadmin' ORDER BY id LIMIT 1")->fetchColumn());
$u = fn(int $id) => user_load($id);
$single = function (int $uid, string $perm) use ($db): void { $db->prepare('INSERT INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, ?, NULL, ?, ?, NULL)')->execute([$uid, $perm, '', time()]); };
$audit = fn() => (string)json_encode($db->query('SELECT action, detail FROM audit_log')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);

// ---- Rechte
t(isset(PERMISSIONS['live.stream'], PERMISSIONS['live.moderate'], ROLE_PERM_TITLES['live.stream']), 'Rechte angelegt (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');
t((int)$db->query("SELECT COUNT(*) FROM role_permissions WHERE permission = 'live.stream'")->fetchColumn() === 0, 'keine Rolle hat „live.stream“ als Vorgabe');
t(!in_array('live.stream', $u($ADM)['permissions'], true) && in_array('live.moderate', $u($ADM)['permissions'], true), 'Systemrolle: moderieren ja, senden nie von selbst');
t(in_array('live.stream', $u($O)['permissions'], true) && in_array('live.stream', $u($R)['permissions'], true), 'Besitzerin und RootAdmin haben es');
t(!in_array('live.stream', roles_guest_permissions(true), true) && roles_guest_hard_stop('live.stream') && uperm_needs_2fa('live.stream'), 'Gäste nie; Einzelrecht verlangt 2FA');
test_2fa_session($O);
t(str_contains(err(fn() => roles_set_perms($u($O), $memRole, ['media.browse', 'live.stream'])), 'nur einzeln'), 'auch die Besitzerin kann es keiner Rolle geben');
$db->prepare("INSERT INTO role_permissions (role_id, permission) VALUES (?, 'live.stream')")->execute([$memRole]);
t(!in_array('live.stream', $u($A)['permissions'], true), 'von Hand in eine Rolle geschrieben: wirkt nicht');
$db->exec("DELETE FROM role_permissions WHERE permission = 'live.stream'");
$single($A, 'live.stream'); $single($B, 'live.stream');
t(!in_array('live.stream', $u($A)['permissions'], true), 'Einzelrecht ohne 2FA am Konto wirkt nicht');
test_2fa_account($A); test_2fa_account($B); test_2fa_account($R); test_2fa_account($M); test_2fa_account($O);
t(in_array('live.stream', $u($A)['permissions'], true), 'mit 2FA am Konto wirkt es');

// ---- Menü/Startseite nur mit eingerichtetem Dienst
$menu = fn() => str_contains((string)json_encode(sitenav_model($u($A))['groups']), 'live.php');
$land = fn() => in_array('live', array_column(landing_services([], ['live.php' => ['href' => 'live.php', 'ok' => true]]), 'key'), true);
t(!glive_installed() && !$menu() && !$land(), 'ohne Dienst: nicht in Menü und Startseite');
file_put_contents("$tmp/owncast", '');
t(glive_installed() && $menu() && $land(), 'mit Dienst: Menü und Startseite');
t(glive_hls_url() === 'https://live.example.org/hls/stream.m3u8' && glive_obs_server() === 'rtmps://live.example.org:1936/live', 'Adressen für VRChat und OBS');

// ---- Öffnen
test_2fa_session($A); test_2fa_off();
t(str_contains(err(fn() => glive_open($u($A), 2, 'x')), 'Zwei-Faktor') && !is_file("$tmp/run/web/soll"), 'Anmeldung ohne 2FA: kein Fenster, kein Wunsch');
test_2fa_session($A);
$prev = $u($A); $prev['preview'] = ['role' => 'x'];
t(str_contains(glive_stream_why($prev), 'Ansicht als Rolle'), '„Ansicht als Rolle“ nur lesend');
t(err(fn() => glive_open($u($A), 7, 'x')) !== '' && err(fn() => glive_open($u($A), 1, 'x')) !== '' && err(fn() => glive_open($u($A), 24, 'x')) !== '' && err(fn() => glive_open($u($A), -1, 'x')) !== '', 'Dauer nur aus der Liste (2, 4, 8, 12 h)');
t(err(fn() => glive_open($u($A), GLIVE_UNLIMITED_HOURS, 'x')) !== '' && !is_file("$tmp/run/web/soll"), '„Unbegrenzt“: Mitglied mit Senderecht abgewiesen');
foreach ([4, 8, 12] as $h) {
    $db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_STATE_KEY]);
    glive_open($u($A), $h, ''); $x = glive_state(); $w = $server();
    t($x['bis'] - $x['auf'] === $h * 3600 && !$x['ub'] && $w === "auf {$x['id']} {$x['bis']}" && glive_server_check($x['id']) === 0 && !glive_server_unlimited($x['id']), "$h h: Ende gesetzt, nicht unbegrenzt");
}
$db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_STATE_KEY]);
$HTTP = [];
t(err(fn() => glive_key($u($A))) !== '' && !$HTTP, 'ohne Fenster kein Schlüssel');
glive_open($u($A), 2, "  Mein\nTitel " . str_repeat('ö', 100));
$s = glive_state();
t($s && $s['uid'] === $A && glive_phase($s) === 'wartet' && $s['bis'] - $s['auf'] === 7200 && mb_strlen($s['titel']) <= GLIVE_TITLE_MAX && !str_contains($s['titel'], "\n"), 'Fenster angefordert, Titel gekürzt und einzeilig');
t($server() === "auf {$s['id']} {$s['bis']}" && glive_phase($s) === 'offen', 'Wunsch an den Server, Server öffnet');
t(str_contains($audit(), 'GhostLive: Sendefenster angefordert'), 'Protokoll: angefordert');
test_2fa_session($B);
t(str_contains(err(fn() => glive_open($u($B), 2, '')), 'nur einen Kanal'), 'zweite Person: nur ein Kanal');
t(err(fn() => glive_key($u($B))) !== '' && err(fn() => glive_close($u($B))) !== '', 'fremdes Fenster: kein Schlüssel, nicht schließen');
t(glive_state_swap('veraltet', ['id' => str_repeat('a', 16)]) === false && glive_state()['id'] === $s['id'], 'Schreiben nur, wenn sich nichts geändert hat');

// ---- Schlüssel: nur einmal, nirgends gespeichert
test_2fa_session($A); $HTTP = [];
$key = glive_key($u($A));
t(preg_match('/^[A-Za-z0-9]{40}$/', $key) === 1 && count($HTTP) === 1 && str_ends_with($HTTP[0][1], '/api/admin/config/streamkeys') && str_contains($HTTP[0][3], $key), 'Schlüssel 40 Zeichen, genau dieser an Owncast');
$dump = '';
foreach (db_tables($db) as $tb) { try { $dump .= json_encode($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE); } catch (Throwable $e) { /* Sicht o. ä. */ } }
$files = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile() && !preg_match('/\.(db|sqlite)(-wal|-shm|-journal)?$/', $f->getFilename())) $files .= file_get_contents($f->getPathname());   // DB-Dateien nie roh öffnen (hebt SQLite-Sperren auf); Inhalt steckt in $dump
session_write_close(); $sess = ''; foreach (glob("$tmp/data/sess_*") ?: [] as $f) $sess .= file_get_contents($f); session_start();
t(strpos($dump . $files . $sess . json_encode($_SESSION), $key) === false, 'Schlüssel weder in Datenbank, Protokollen, Sitzung noch Dateien');
t(glive_key($u($A)) !== $key, 'jeder Abruf ist ein neuer Schlüssel');

// ---- Schließen: Sperre, Löschung, Sitzungen, Rechteentzug, Wartung, Lockdown, Not-Stopp
$flush = function () use ($tmp): void { @unlink("$tmp/data/ghostlive-online"); };
$fresh = function () use ($u, $A, $server, $db): string {
    $db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_STATE_KEY]);
    test_2fa_session($A); glive_open($u($A), 2, 'T'); $server(); return glive_state()['id'];
};
$closed = function (string $id, string $label) use ($server): void {
    $code = glive_server_check($id);
    t($code === 3 && glive_state()['zu'] > 0 && glive_phase(glive_state()) === 'zu', $label);
};
$id = $fresh(); t(glive_server_check($id) === 0 && glive_server_check(str_repeat('0', 16)) === 3 && glive_server_check($id) === 0, 'Server-Prüfung: erlaubt; unbekannte Kennung nein');
user_bump_sessions($A); $closed($id, '„alle Sitzungen beenden“ schließt');
$id = $fresh(); $db->prepare("DELETE FROM user_permissions WHERE user_id = ? AND permission = 'live.stream'")->execute([$A]); $closed($id, 'Rechteentzug schließt'); $single($A, 'live.stream');
$id = $fresh(); $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]); $closed($id, 'deaktiviertes Konto schließt'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);
$id = $fresh(); $bid = ban_create($u($O), ['who' => 'anna' . $tag, 'reason' => 'Test-Bann wegen Test', 'category' => 'other']); $closed($id, 'Bann schließt');
ban_lift($u($O), $bid, 'Test vorbei'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);
$id = $fresh(); set_setting('maintenance', '1'); $closed($id, 'Wartungsmodus schließt');
test_2fa_session($A); t(str_contains(err(fn() => glive_open($u($A), 2, '')), 'Wartung'), '… und kein neues Fenster'); set_setting('maintenance', '0');
$id = $fresh(); file_put_contents("$tmp/lockdown.json", '{"v":1,"aktiv":true}'); $closed($id, 'Lockdown schließt'); unlink("$tmp/lockdown.json");
$id = $fresh(); touch("$tmp/ghostlive.aus"); $closed($id, 'Not-Stopp auf dem Server schließt'); unlink("$tmp/ghostlive.aus");

$id = $fresh(); $HTTP = []; test_2fa_session($A); glive_close($u($A));
t(glive_state()['grund'] === 'beendet' && str_starts_with((string)$server(), "zu $id") && count($HTTP) === 2 && str_ends_with($HTTP[1][1], '/api/admin/disconnect'), 'selbst beenden: Wunsch „zu“, Schlüssel ersetzt, getrennt');
$fresh(); test_2fa_session($M); test_2fa_off();
t(str_contains(err(fn() => glive_close($u($M))), 'Zwei-Faktor') && !glive_state()['zu'], 'fremde Sendung beenden: nicht ohne 2FA-Anmeldung');
test_2fa_session($M); glive_close($u($M)); t(glive_state()['grund'] === 'Moderation', 'Moderation darf mit 2FA eine fremde Sendung beenden'); $server();

// ---- Not-Stopp der Zentrale
$fresh();
test_2fa_session($A); t(err(fn() => admin_glive_post('glive_stop', [], $u($A))) !== '' && !glive_web_stop(), 'Not-Stopp nicht für Sendende ohne Recht');
test_2fa_session($M); test_2fa_off(); t(str_contains(err(fn() => admin_glive_post('glive_stop', [], $u($M))), 'Zwei-Faktor'), 'ohne 2FA-Anmeldung kein Not-Stopp');
test_2fa_session($M); $pm = $u($M); $pm['preview'] = ['role' => 'x']; t(err(fn() => admin_glive_post('glive_stop', [], $pm)) !== '' && !glive_web_stop(), 'Ansicht als Rolle: nur lesend');
$view = function (int $who) use ($u): string { test_2fa_session($who); ob_start(); admin_glive_view($u($who)); return (string)ob_get_clean(); };
$msg = admin_glive_post('glive_stop', [], $u($M));
t(glive_web_stop() && glive_state()['grund'] === 'Not-Stopp' && str_contains($audit(), 'GhostLive: Not-Stopp'), 'Not-Stopp: Fenster zu, protokolliert');
t(str_contains($msg, 'wird beendet') && str_contains($view($M), 'Die laufende Sendung wird beendet'), 'solange der Server offen ist: „wird beendet“, nie „beendet“');
$server();
t(str_contains($view($M), 'Die Sendung ist beendet.') && !str_contains($view($M), 'wird beendet'), 'nach dem Schließen durch den Server: „beendet“');
test_2fa_session($A); t(str_contains(err(fn() => glive_open($u($A), 2, '')), 'Not-Stopp'), 'danach kein neues Fenster');
test_2fa_session($M); t(err(fn() => admin_glive_post('glive_release', [], $u($M))) !== '' && glive_web_stop(), 'Aufheben nicht durch die Moderation');
test_2fa_session($R); admin_glive_post('glive_release', [], $u($R)); t(!glive_web_stop(), 'RootAdmin hebt auf');
test_2fa_session($R); glive_open($u($R), 2, ''); $server(); t(glive_phase(glive_state()) === 'offen', 'RootAdmin sendet mit 2FA-Anmeldung ohne zweite Abfrage'); glive_close($u($R)); $server();

// ---- Fenster aus dem Terminal (nur root, ohne web-id): die Zentrale zeigt es, der Not-Stopp meldet ehrlich
$db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_STATE_KEY]); @unlink("$tmp/run/web-id"); @unlink("$tmp/run/web-ergebnis");
file_put_contents("$tmp/run/offen", (time() + 3600) . "\n");
t(str_contains($view($M), 'aus dem Terminal'), 'Zentrale zeigt das Terminal-Fenster an');
$msg = admin_glive_post('glive_stop', [], $u($M));
t(str_contains($msg, 'wird beendet') && str_contains($view($M), 'Die laufende Sendung wird beendet'), 'Not-Stopp bei Terminal-Fenster: „wird beendet“');
t(str_contains(err(fn() => glive_release($u($O))), 'wird noch beendet') && glive_web_stop(), 'Aufheben erst, wenn der Server zu ist (sonst liefe die Sendung weiter)');
unlink("$tmp/run/offen");
t(str_contains($view($M), 'Die Sendung ist beendet.'), '… und „beendet“, wenn der Server es geschlossen hat');
t(admin_glive_post('glive_stop', [], $u($M)) === 'Not-Stopp ausgelöst: neue Fenster gesperrt, es läuft keine Sendung.', 'ohne Sendung sagt die Meldung das');
glive_release($u($O));

// ---- Statusabfrage: höchstens alle 5 s an Owncast
$flush(); $HTTP = []; $ON = true; $a1 = glive_online(); $ON = false; $a2 = glive_online();
t($a1 && $a2 && count($HTTP) === 1, 'Antwort 5 s zwischengespeichert');
$GLOBALS['__glive_now'] = time() + GLIVE_STATUS_TTL + 1; t(!glive_online() && count($HTTP) === 2 && !glive_online(true) && count($HTTP) === 3, 'danach neu; die Zentrale fragt immer frisch'); unset($GLOBALS['__glive_now']); $flush();

// ---- Server lehnt ab / antwortet nicht
$db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_STATE_KEY]);
test_2fa_session($A); glive_open($u($A), 2, ''); $server('abgelehnt');
t(glive_phase(glive_state()) === 'zu' && str_contains(glive_end_text(glive_state()), 'abgelehnt'), 'Server lehnt ab: Fenster zu, Grund sichtbar');
glive_open($u($A), 2, ''); $GLOBALS['__glive_now'] = time() + GLIVE_WAIT_MAX + 5;
t(glive_phase(glive_state()) === 'zu' && str_contains(glive_end_text(glive_state()), 'nicht geantwortet'), 'Server antwortet nicht: Fenster verfällt'); unset($GLOBALS['__glive_now']); $server();
rename("$tmp/run/web", "$tmp/run/web.weg"); $db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_STATE_KEY]);
t(str_contains(err(fn() => glive_open($u($A), 2, '')), 'nicht bereit') && glive_state()['zu'] > 0, 'ohne Server-Ablage: verständlicher Hinweis, nichts bleibt offen');
rename("$tmp/run/web.weg", "$tmp/run/web");

// ---- Melden
$fresh(); foreach (glob("$tmp/data/nexuswarn/rate_*") ?: [] as $f) unlink($f);
t(str_contains(glive_report(null, 'abuse', "böse\nWorte", '203.0.113.7'), 'Danke'), 'Gast kann melden');
glive_report($u($B), 'spam', '', '203.0.113.8');
$q = $db->query("SELECT * FROM am_queue WHERE kind = 'live'")->fetchAll(PDO::FETCH_ASSOC);
t(count($q) === 1 && (int)$q[0]['scope_id'] === 0 && (int)$q[0]['user_id'] === $A && $q[0]['status'] === 'open' && str_contains($q[0]['detail'], 'böse Worte'), 'eine Prüf-Aufgabe je Sendung in der Auto-Moderation');
t(strpos((string)json_encode($q), '203.0.113') === false && strpos($audit(), '203.0.113') === false, 'keine IP gespeichert');
glive_report(null, 'other', '', '203.0.113.9'); glive_report(null, 'other', '', '203.0.113.9'); glive_report(null, 'other', '', '203.0.113.9');
t(str_contains(err(fn() => glive_report(null, 'other', '', '203.0.113.9')), 'Zu viele'), 'gedrosselt je Adresse');
t(err(fn() => glive_report(null, 'quatsch', '', '203.0.113.10')) !== '', 'Grund nur aus der Liste');
for ($i = 0; $i < 40; $i++) glive_report(null, 'scam', "Text$i " . str_repeat('lang ', 60), "198.51.100.$i");
$d = (string)$db->query("SELECT detail FROM am_queue WHERE kind = 'live' AND status = 'open'")->fetchColumn();
t((int)$db->query("SELECT COUNT(*) FROM am_queue WHERE kind = 'live'")->fetchColumn() === 1 && str_contains($d, AM_REPORT_REASONS['scam'] . ' ×40') && str_contains($d, AM_REPORT_REASONS['abuse'] . ' ×1'), 'über der Gesamtgrenze zählt jede Meldung mit Grund weiter');
t(mb_strlen($d) <= 600 && !str_contains($d, 'Text39') && str_contains($d, 'böse Worte'), 'freier Text gekürzt bzw. dann weggelassen, Liste höchstens 600 Zeichen');
test_2fa_session($O); t(am_decide((int)$q[0]['id'], $u($O), 'approve', '') !== '', 'Moderation kann die Meldung abschließen');
glive_close($u($A)); $server();
t(str_contains(err(fn() => glive_report(null, 'spam', '', '203.0.113.11')), 'keine Sendung'), 'ohne Sendung keine Meldung');

// ---- Konto-Export: nur Zeiten
$id = $fresh();
$x = glive_export_user($A);
t(array_keys($x['letztes_sendefenster'] ?? []) === ['geoeffnet', 'vorgesehen_bis', 'beendet'] && $x['letztes_sendefenster']['beendet'] === null && !str_contains((string)json_encode($x), 'Anna') && glive_export_user($B) === [], 'Export: nur eigene Zeiten');
require_once $root . '/inc/modules/me.php';
t(isset(me_export($u($A))['ghostlive']) && !isset(me_export($u($B))['ghostlive']), 'Konto-Export enthält das Sendefenster');

// ---- zwei getrennte Listen: „nur einzeln“ (live.stream) und „nur die Besitzerin vergibt“
t(in_array('live.stream', ROLE_SINGLE_ONLY_PERMS, true) && !in_array('live.stream', ROLE_OWNER_GRANT_PERMS, true) && !in_array('live.stream', ROLE_GREY_PERMS, true), '„nur einzeln“ heißt nicht „nur Besitzerin“');
$mem = $user('Carl'); test_2fa_account($mem);
test_2fa_session($R);
t(in_array('live.stream', $u($R)['permissions'], true) && err(fn() => uperm_grant($u($R), $mem, 'live.stream', null, '', ['via' => 'web'])) === '' && in_array('live.stream', $u($mem)['permissions'], true), 'RootAdmin hat live.stream und darf es einzeln vergeben');
test_2fa_session($M); t(err(fn() => uperm_grant($u($M), $B, 'live.stream', null, '', ['via' => 'web'])) !== '', 'Moderation vergibt es nicht');

// ---- Prüfprogramm ohne Datenbank: nie Rückgabe 0 oder 3
file_put_contents("$tmp/nodb.php", '<?php define("DATA_DIR", ' . var_export("$tmp/data", true) . '); $GLOBALS["__db_cfg"] = ["driver" => "mysql", "host" => "127.0.0.1", "port" => 1, "name" => "x_test", "user" => "x", "pass" => "x", "prefix" => "", "socket" => ""];');
foreach (['stopp', 'pruefen ' . str_repeat('a', 16)] as $args) {
    $o = []; exec(escapeshellarg(PHP_BINARY) . ' -d auto_prepend_file=' . escapeshellarg("$tmp/nodb.php") . ' ' . escapeshellarg($root . '/tools/ghostlive.php') . ' ' . $args . ' 2>/dev/null', $o, $rc);
    t($rc === 1, 'Datenbank weg: „' . explode(' ', $args)[0] . '“ meldet Fehler statt „frei/erlaubt“ (' . $rc . ')');
}

$o = []; exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("DATA_DIR", ' . var_export("$tmp/data", true) . '); $argv = ["x", "stopp"]; require ' . var_export($root . '/tools/ghostlive.php', true) . ';') . ' 2>/dev/null', $o, $rc);
t(db_is_mysql() || ($rc === 0 && $o === ['GLIVE-OK']), 'frei: Rückgabe 0 und das feste Wort (' . $rc . ' ' . implode('|', $o) . ')');

// ---- „Unbegrenzt“: nur das echte Besitzerinnen-Konto
$single($O, 'live.stream');
$wipe = function () use ($db, $tmp): void { $db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_STATE_KEY]); @unlink("$tmp/run/offen"); @unlink("$tmp/run/web-id"); @unlink("$tmp/run/web-ergebnis"); @unlink("$tmp/run/web/soll"); };
foreach (['Mitglied' => $A, 'RootAdmin' => $R] as $who => $uid) {
    $wipe(); test_2fa_session($uid);
    t(!glive_may_unlimited($u($uid)) && err(fn() => glive_open($u($uid), GLIVE_UNLIMITED_HOURS, '')) !== '' && glive_state() === null && !is_file("$tmp/run/web/soll"), "$who: „Unbegrenzt“ abgewiesen, kein Wunsch");
}
$wipe(); test_2fa_session($O);
$po = $u($O); $po['preview'] = ['role' => 'x'];
t(glive_may_unlimited($u($O)) && !glive_may_unlimited($po) && err(fn() => glive_open($po, GLIVE_UNLIMITED_HOURS, '')) !== '' && !glive_may_unlimited(null), '„Ansicht als Rolle“ nie unbegrenzt');
glive_open($u($O), GLIVE_UNLIMITED_HOURS, 'Lang'); $x = glive_state();
t($x['ub'] === 1 && $x['bis'] === 0 && glive_phase($x) === 'wartet' && $server() === "auf {$x['id']} unbegrenzt" && glive_phase($x) === 'offen' && glive_server_window() === GLIVE_UNLIMITED, 'Besitzerin: unbegrenzt, Wunsch und Merkdatei mit dem Wort');
$GLOBALS['__glive_now'] = time() + 40 * 86400;
t(glive_phase(glive_state()) === 'offen' && glive_server_check($x['id']) === 0 && glive_server_unlimited($x['id']), 'läuft auch nach Wochen nicht ab');
unset($GLOBALS['__glive_now']);
t(glive_export_user($O)['letztes_sendefenster']['vorgesehen_bis'] === 'unbegrenzt' && str_contains($audit(), '· unbegrenzt'), 'Export und Protokoll nennen „unbegrenzt“');
t(str_contains($view($M), 'ohne Zeitbegrenzung'), 'Zentrale: ohne Zeitbegrenzung');
$tool = function (string $id, string $cmd = 'pruefen', bool $more = true) use ($tmp, $root): array {
    $o = []; exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('define("DATA_DIR", ' . var_export("$tmp/data", true) . '); define("SV_SUPERUSERS_FILE", ' . var_export("$tmp/superusers", true) . '); define("VPN_LOCKDOWN_FILE", ' . var_export("$tmp/lockdown.json", true) . '); '
        . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '') . '$argv = ["x", "' . $cmd . '", "' . $id . '"' . ($more ? ', "merkmale"' : '') . ']; require ' . var_export($root . '/tools/ghostlive.php', true) . ';') . ' 2>/dev/null', $o, $rc);
    return [$rc, implode('|', $o)];
};
t($tool($x['id']) === [0, "GLIVE-OK BESITZERIN:$O UNBEGRENZT"], 'Prüfprogramm bestätigt unbegrenzt (' . implode(' ', $tool($x['id'])) . ')');
t($tool($x['id'], 'pruefen', false) === [0, 'GLIVE-OK'], 'ohne „merkmale“ (älterer Wächter) nur „GLIVE-OK“');
user_bump_sessions($O); t(glive_server_check($x['id']) === 3 && !glive_server_unlimited($x['id']), 'unbegrenzt: „alle Sitzungen beenden“ schließt');
// manipulierte Datenbank: unbegrenzt für ein anderes Konto
foreach (['Mitglied' => $A, 'RootAdmin' => $R] as $who => $uid) {
    $wipe(); $fake = ['id' => str_repeat('b', 16), 'uid' => $uid, 'ver' => (int)$u($uid)['session_version'], 'titel' => '', 'name' => $who, 'auf' => time(), 'bis' => 0, 'ub' => 1, 'zu' => 0, 'grund' => ''];
    set_setting(GLIVE_STATE_KEY, json_encode($fake));
    t(!glive_server_unlimited($fake['id']) && $tool($fake['id'])[0] === 3 && glive_state()['zu'] > 0, "gefälschter Eintrag „unbegrenzt“ ($who): Prüfung sagt nein");
}
// ein Fenster mit Ende bleibt ohne den Zusatz
$wipe(); test_2fa_session($O); glive_open($u($O), 2, ''); $x = glive_state(); $server();
t($tool($x['id']) === [0, "GLIVE-OK BESITZERIN:$O"] && preg_match('/^(1 h 59|2 h 0) min$/', glive_rest($x['bis'])) === 1, 'mit Ende: ohne „UNBEGRENZT“, Restzeit ' . glive_rest($x['bis']));
glive_close($u($O)); $server();
// der Server hat wegen fehlendem Sender geschlossen
$wipe(); glive_open($u($O), 2, ''); $x = glive_state(); $server('leer');
t(glive_phase(glive_state()) === 'zu' && str_contains(glive_end_text(glive_state()), '60 Minuten ohne Sender'), 'ohne Sender geschlossen: Grund sichtbar');
$wipe();

// ---- Fester Schlüssel (nur echtes Konto der Besitzerin); der root-Wächter ist hier nur Attrappe
$festw = "$tmp/run/web/fest-soll";
$norate = function () use ($tmp): void { foreach (glob("$tmp/data/nexuswarn/rate_*") ?: [] as $f) unlink($f); };
$clean = function () use ($wipe, $norate, $tmp, $db): void { $wipe(); $norate(); foreach (['web/fest-soll', 'web/fest-neu', 'fest-ergebnis', 'fest-aktiv', 'fest-stand'] as $f) @unlink("$tmp/run/$f"); $db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_FEST_REQ_KEY]); };
foreach (['Mitglied' => $A, 'RootAdmin' => $R] as $who => $uid) {
    $clean(); test_2fa_session($uid);
    t(err(fn() => glive_fest_request($u($uid), 'neu', true)) !== '' && err(fn() => glive_fest_request($u($uid), 'weg', true)) !== '' && err(fn() => glive_fest_take($u($uid))) !== '' && !is_file($festw), "$who: kein fester Schlüssel");
}
$clean(); test_2fa_session($O); $po = $u($O); $po['preview'] = ['role' => 'x'];
t(err(fn() => glive_fest_request($po, 'neu', true)) !== '' && !is_file($festw), '„Ansicht als Rolle“: kein fester Schlüssel');
test_2fa_off(); t(str_contains(err(fn() => glive_fest_request($u($O), 'neu', false)), 'Zwei-Faktor'), 'ohne 2FA-Anmeldung abgewiesen');
test_2fa_session($O); $HTTP = [];
glive_fest_request($u($O), 'neu', false);
$req = glive_fest_request_raw();
t($req && trim((string)file_get_contents($festw)) === "neu {$req['id']}" && glive_fest_phase($u($O)) === 'wartet' && !$HTTP, 'Wunsch „neu“ an den Server; die Webseite setzt selbst nichts');
t($tool($req['id'], 'fest', false) === [0, "GLIVE-OK BESITZERIN:$O"], 'Prüfprogramm bestätigt den Wunsch');
t($tool(str_repeat('c', 16), 'fest', false)[0] === 3, 'erfundener Wunsch: nein');
set_setting(GLIVE_STOP_KEY, 'x'); t($tool($req['id'], 'fest', false)[0] === 3, 'Not-Stopp: kein neuer Schlüssel'); set_setting(GLIVE_STOP_KEY, '');
foreach (['Mitglied' => $A, 'RootAdmin' => $R] as $who => $uid) {
    set_setting(GLIVE_FEST_REQ_KEY, json_encode(['id' => str_repeat('d', 16), 'was' => 'neu', 'uid' => $uid, 'ver' => (int)$u($uid)['session_version'], 'at' => time()]));
    t($tool(str_repeat('d', 16), 'fest', false)[0] === 3, "gefälschter Wunsch ($who): nein");
}
set_setting(GLIVE_FEST_REQ_KEY, json_encode($req));
user_bump_sessions($O); t($tool($req['id'], 'fest', false)[0] === 3, '„alle Sitzungen beenden“: Wunsch ungültig');
$clean(); test_2fa_session($O); glive_fest_request($u($O), 'neu', false); $req = glive_fest_request_raw();
$FIXED = 'Fest' . bin2hex(random_bytes(20));
$deliver = function () use (&$req, &$FIXED, $tmp): void { file_put_contents("$tmp/run/web/fest-neu", "{$req['id']} $FIXED\n"); file_put_contents("$tmp/run/fest-ergebnis", "{$req['id']} neu\n"); file_put_contents("$tmp/run/fest-stand", time() . "\n"); };
$deliver();
t(glive_fest_phase($u($O)) === 'bereit' && glive_fest_since() > 0, 'neuer Schlüssel liegt bereit');
test_2fa_session($R); t(err(fn() => glive_fest_take($u($R))) !== '' && is_file("$tmp/run/web/fest-neu"), 'RootAdmin holt ihn nicht ab');
test_2fa_session($O);
t(glive_fest_take($u($O)) === $FIXED && !is_file("$tmp/run/web/fest-neu") && err(fn() => glive_fest_take($u($O))) !== '' && glive_fest_phase($u($O)) === '', 'genau einmal abholbar, Datei weg');
$dump = '';
foreach (db_tables($db) as $tb) { try { $dump .= json_encode($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE); } catch (Throwable $e) { /* Sicht o. ä. */ } }
$files = '';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile() && !preg_match('/\.(db|sqlite)(-wal|-shm|-journal)?$/', $f->getFilename())) $files .= file_get_contents($f->getPathname());
t(strpos($dump . $files . json_encode($_SESSION) . json_encode(glive_export_user($O)) . json_encode(me_export($u($O))), $FIXED) === false, 'fester Schlüssel in keiner Datenbank, keinem Protokoll, keiner Sitzung, keinem Export');
$deliver(); $GLOBALS['__glive_now'] = time() + GLIVE_FEST_TTL + 5; t(err(fn() => glive_fest_take($u($O))) !== '' && !is_file("$tmp/run/web/fest-neu"), 'zu spät: nichts mehr, Datei weg'); unset($GLOBALS['__glive_now']);
// mit offenem Fenster: Rückfrage
$clean(); test_2fa_session($O); glive_open($u($O), 2, ''); $server(); touch("$tmp/run/fest-aktiv");
t(str_contains(err(fn() => glive_fest_request($u($O), 'neu', false)), 'getrennt') && str_contains(err(fn() => glive_fest_request($u($O), 'weg', false)), 'getrennt') && !is_file($festw), 'laufendes Fenster: erst bestätigen');
glive_fest_request($u($O), 'weg', true); t(str_starts_with((string)file_get_contents($festw), 'weg '), '… bestätigt: Löschwunsch');
$norate(); set_setting(GLIVE_STOP_KEY, 'x'); @unlink($festw); glive_fest_request($u($O), 'weg', true); $req = glive_fest_request_raw();
t(is_file($festw) && $tool($req['id'], 'fest', false)[0] === 0, 'Löschen geht auch bei Not-Stopp'); set_setting(GLIVE_STOP_KEY, '');
$norate(); for ($i = 0; $i < 3; $i++) glive_fest_request($u($O), 'weg', true);
t(str_contains(err(fn() => glive_fest_request($u($O), 'weg', true)), 'Zu schnell'), 'Rate-Grenze');
t(glive_state()['einmal'] === 0, 'Fenster: noch kein Einmal-Schlüssel'); glive_key($u($O)); t(glive_state()['einmal'] === 1, 'Einmal-Schlüssel ersetzt den festen für dieses Fenster');
glive_close($u($O)); $server(); $clean();

// ---- alter Server-Teil: verständlich sagen statt still scheitern
$clean(); test_2fa_session($O); @unlink("$tmp/run/modul");
t(glive_module_old() && err(fn() => glive_open($u($O), 8, '')) === GLIVE_OLD_TEXT && err(fn() => glive_open($u($O), GLIVE_UNLIMITED_HOURS, '')) === GLIVE_OLD_TEXT && err(fn() => glive_fest_request($u($O), 'neu', false)) === GLIVE_OLD_TEXT && !is_file($festw), 'alter Server-Teil: 8 h, unbegrenzt und fester Schlüssel mit Hinweis abgelehnt');
t(err(fn() => glive_open($u($O), 4, '')) === '', '… 4 h gehen auch dort');
file_put_contents("$tmp/run/modul", "2\n"); $clean(); t(!glive_module_old() && err(fn() => glive_open($u($O), 8, '')) === '', 'neuer Server-Teil: ohne Hinweis'); $clean();
foreach (['speicher' => 'speicher', 'fehler' => 'fehler'] as $code => $want) { $norate(); glive_fest_request($u($O), 'neu', false); $r = glive_fest_request_raw(); file_put_contents("$tmp/run/fest-ergebnis", "{$r['id']} $code\n"); t(glive_fest_phase($u($O)) === $want, "Ergebnis „{$code}“ wird unterschieden"); }
t(str_contains((string)file_get_contents($root . '/datenschutz.php'), 'gelten nur im offenen Fenster und werden danach gelöscht'), 'Datenschutz: berichtigter Satz');
$clean();

// ---- Bildqualität: feste Liste, Wunschformat, alter Server-Teil
$wish = fn(): string => trim((string)@file_get_contents("$tmp/run/web/soll"));
file_put_contents("$tmp/run/modul", "3\n"); test_2fa_session($O);
foreach (['obs' => [false, 'obs'], 'obs-klein' => [true, 'obs'], 'leistung' => [false, 'leistung'], 'ausgeglichen' => [false, 'ausgeglichen'], 'qualitaet' => [true, 'qualitaet']] as $want => [$small, $mode]) {
    $clean(); glive_open($u($O), 2, '', $mode, $small); $x = glive_state();
    t($wish() === "auf {$x['id']} {$x['bis']} $want" && $x['modus'] === $mode && $x['klein'] === ($small && $mode === 'obs' ? 1 : 0), "Wunsch „{$want}“");
}
$clean(); t(err(fn() => glive_open($u($O), 2, '', 'ultra')) !== '' && err(fn() => glive_open($u($O), 2, '', 'obs-klein')) !== '' && $wish() === '', 'Qualität nur aus der Liste');
file_put_contents("$tmp/run/modul", "2\n"); $clean();
t(!glive_module_modes() && err(fn() => glive_open($u($O), 2, '', 'leistung')) === GLIVE_OLD_TEXT && err(fn() => glive_open($u($O), 2, '', 'obs', true)) === GLIVE_OLD_TEXT, 'alter Server-Teil: andere Qualität mit Hinweis abgelehnt');
glive_open($u($O), 2, ''); $x = glive_state(); t($wish() === "auf {$x['id']} {$x['bis']}", '… „Wie in OBS“ geht dort, Wunsch im alten Format');
file_put_contents("$tmp/run/modul", "3\n"); $clean();

// ---- Hinweise zum Eingang und ungefähre Zuschauerzahl
$status = []; $extinf = "#EXTINF:2.0,\na\n#EXTINF:2.0,\nb\n#EXTINF:2.0,\nc\n"; $codecs = 'avc1.64002a,mp4a.40.2';
$before = $GLOBALS['__glive_http'];
$GLOBALS['__glive_http'] = function (string $method, string $url) use (&$status, &$extinf, &$codecs): array {
    if (str_ends_with($url, '/api/admin/status')) return [200, json_encode($status)];
    if (str_ends_with($url, '/hls/0/stream.m3u8')) return [200, $extinf];
    if (str_ends_with($url, '/hls/stream.m3u8')) return [200, "#EXT-X-STREAM-INF:CODECS=\"$codecs\"\n0/stream.m3u8\n"];
    return [200, '{}'];
};
$good = ['online' => true, 'viewerCount' => 12, 'broadcaster' => ['streamDetails' => ['videoCodec' => 'H.264', 'audioCodec' => 'AAC', 'videoBitrate' => 6000, 'width' => 1920, 'height' => 1080, 'framerate' => 60]]];
$info = function (string $mode) use ($tmp): array { @unlink("$tmp/data/ghostlive-info.json"); return glive_input_info($mode); };   // ohne Zwischenspeicher
$hints = fn(string $mode): string => implode(' | ', $info($mode)['h']);
$status = ['online' => false]; t($info('obs') === ['h' => [], 'z' => null], 'ohne Sendung keine Hinweise und keine Zahl');
$status = $good; t($info('obs') === ['h' => [], 'z' => 11] && $info('qualitaet')['h'] === [], 'Q3 passender Eingang: die eigene Abfrage ist abgezogen (12 → 11)');
$status['viewerCount'] = 0; $z0 = $info('obs')['z']; $status['viewerCount'] = 1; t($z0 === 0 && $info('obs')['z'] === 0, 'Q3 nie unter 0');
$status['viewerCount'] = 80; $a = $hints('obs'); $status['viewerCount'] = 81; t($a === '' && str_contains($hints('obs'), '80 oder mehr'), 'ab 80 Zuschauenden ein Hinweis');
$status = $good; $extinf = "#EXTINF:8.3,\na\n#EXTINF:8.3,\nb\n#EXTINF:8.3,\nc\n";
t(str_contains($hints('obs'), 'Keyframe-Abstand') && $hints('leistung') === '', 'zu großer Keyframe-Abstand: nur beim Durchreichen');
$extinf = "#EXTINF:8.3,\nclip\n#EXTINF:2.0,\nb\n#EXTINF:2.0,\nc\n"; t($hints('obs') === '', '… ein langes erstes Stück (Offline-Clip) zählt nicht');
$codecs = 'avc1.f4002a,mp4a.40.2'; t(str_contains($hints('obs'), '4:4:4'), '10 Bit bzw. 4:4:4 wird erkannt'); $codecs = 'avc1.64002a,mp4a.40.2';
$status['broadcaster']['streamDetails'] = ['videoCodec' => 'Unknown', 'audioCodec' => 'MP3', 'videoBitrate' => 7900, 'height' => 1440, 'framerate' => 30];
$x = $hints('obs'); t(str_contains($x, 'nicht H.264') && str_contains($x, 'nicht AAC') && str_contains($x, 'Grenze von 8000') && str_contains($x, 'mehr als 1080p'), 'falscher Codec, Ton, Bitrate, Auflösung');
$status['broadcaster']['streamDetails'] = ['videoCodec' => 'H.264', 'audioCodec' => 'AAC', 'videoBitrate' => 4000, 'height' => 720, 'framerate' => 30];
$x = $hints('qualitaet'); t(str_contains($x, 'kleiner als die gewählte Stufe') && str_contains($x, 'weniger Bilder') && $hints('leistung') === '', 'Quelle kleiner als die Stufe: Hinweis');

// Q6: 1 s je Anfrage, kurz zwischengespeichert, höchstens eine gleichzeitig
$calls = []; $inner = $GLOBALS['__glive_http'];
$GLOBALS['__glive_http'] = function (string $method, string $url, array $headers = [], string $body = '', int $timeout = 0) use (&$calls, $inner): array { $calls[] = $timeout; return $inner($method, $url); };
$status = $good; @unlink("$tmp/data/ghostlive-info.json");
glive_input_info('obs'); glive_input_info('obs'); glive_input_info('leistung');
t($calls === [1, 1, 1], 'Q6 drei Fragen mit je 1 s, danach aus dem Zwischenspeicher (' . implode(',', $calls) . ')');
$calls = []; $GLOBALS['__glive_now'] = time() + GLIVE_INFO_TTL + 1;
$lock = fopen("$tmp/data/ghostlive-info.json.lock", 'c'); flock($lock, LOCK_EX);
$x = glive_input_info('obs'); t($calls === [] && $x['z'] === 11, 'Q6 läuft schon eine Anfrage: keine zweite, letzter Stand');
flock($lock, LOCK_UN); fclose($lock); glive_input_info('obs'); t(count($calls) === 3, 'Q6 Gegenprobe: ohne Sperre wird neu gefragt');
unset($GLOBALS['__glive_now']); @unlink("$tmp/data/ghostlive-info.json");
$GLOBALS['__glive_http'] = $before;

// Q8: Felder, die keine Zeichenkette sind, werfen keinen Fehler und landen nie in der Anzeige
$bad = json_encode(['id' => str_repeat('a', 16), 'uid' => 1, 'titel' => ['x'], 'name' => ['y'], 'modus' => ['obs'], 'grund' => ['z'], 'bis' => time() + 60]);
$x = null; $e = err(function () use (&$x, $bad) { set_error_handler(fn($n, $m) => throw new ErrorException($m)); try { $x = glive_state($bad); } finally { restore_error_handler(); } });
t($e === '' && $x['modus'] === 'obs' && $x['titel'] === '' && $x['name'] === '' && $x['grund'] === '', 'Q8 Felder statt Zeichenketten: kein Fehler ' . $e);
t(glive_state(json_encode(['id' => ['a']])) === null, 'Q8 Kennung als Feld: kein Fenster');
$js = (string)file_get_contents($root . '/assets/js/live.js');
t(str_contains($js, 'Animation abspielen') && !str_contains($js, 'stop.hidden = true'), 'Q7 der Knopf bleibt und schaltet um');
t(str_contains((string)file_get_contents($root . '/docs/hilfe/de/ghostlive.md'), 'bis 660 Mbit/s') && str_contains((string)file_get_contents($root . '/docs/hilfe/de/ghostlive.md'), 'nur eine Schätzung'), 'Q4 Hilfe: Leitung und ungefähre Zahl');

// ---- Löschung
$id = $fresh();
t(array_key_exists('ghostlive', kl_schritte()), 'Kontolöschung kennt GhostLive');
glive_delete_user($A);
$s = glive_state();
t($s['uid'] === 0 && $s['name'] === '' && $s['titel'] === '' && $s['zu'] > 0 && str_starts_with((string)$server(), "zu $id"), 'Löschung: Fenster zu, Name und Titel weg');

// ---- Seite über einen Test-Server
$db->prepare('DELETE FROM settings WHERE key = ?')->execute([GLIVE_STATE_KEY]);
foreach (glob("$tmp/data/nexuswarn/rate_*") ?: [] as $f) unlink($f);
if (db_is_mysql()) file_put_contents("$tmp/db.json", json_encode($GLOBALS['__db_cfg']));
$port = 18700 + random_int(0, 250);
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/_ghostlive_router.php'], [['pipe', 'r'], ['file', "$tmp/server.log", 'a'], ['file', "$tmp/server.log", 'a']], $pipes, $root,
    getenv() + ['GNL_TMP' => $tmp]);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(50000);
$http = function (string $path, ?array $post = null, string $jar = 'g', bool $origin = true) use ($port, $tmp): array {
    $ch = curl_init("http://127.0.0.1:$port$path");
    $head = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_COOKIEFILE => "$tmp/jar-$jar", CURLOPT_COOKIEJAR => "$tmp/jar-$jar", CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$head) { $head[] = trim($line); return strlen($line); }]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); if ($origin) curl_setopt($ch, CURLOPT_HTTPHEADER, ["Origin: http://127.0.0.1:$port"]); }
    $body = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, $body, implode("\n", $head)];
};
[$c, $b, $h] = $http('/live.php');
t($c === 200 && str_contains($b, 'Gerade ist nichts live') && !str_contains($b, 'id="lv-video"') && !str_contains($b, 'Selbst senden') && !str_contains($b, 'hls.min.js'), 'Gast: nichts live, kein Senden-Bereich, kein Player-Skript');
t(str_contains($b, 'poster="assets/media/ghostlive-offline.jpg"') && str_contains($b, 'data-src="assets/media/ghostlive-offline.mp4"') && !str_contains($b, 'autoplay') && is_file("$root/assets/media/ghostlive-offline.jpg") && is_file("$root/assets/media/ghostlive-offline.mp4"), 'offline: eigenes Bild; ohne Skript nur das Standbild');
t(str_contains($h, "media-src 'self' blob: https://live.example.org") && str_contains($h, "connect-src 'self' https://live.example.org") && str_contains($b, 'https://live.example.org/hls/stream.m3u8'), 'CSP nur mit der eigenen Live-Adresse; Adresse zum Kopieren');
$http('/__login?uid=' . $A, null, 'a');
[$c, $b] = $http('/live.php', null, 'a');
preg_match('/name="csrf-token" content="([^"]+)"/', $b, $m); $csrf = $m[1] ?? '';
t($c === 200 && str_contains($b, 'Sendefenster öffnen') && $csrf !== '', 'Sendende: Formular');
t(preg_match_all('/<input type="radio" name="hours" value="(\d+)"/', $b, $m) === 4 && $m[1] === ['2', '4', '8', '12'] && str_contains($b, 'value="2" checked') && !preg_match('/unbegrenzt/i', $b), 'vier Dauern, Vorgabe 2 h, kein „Unbegrenzt“ im HTML');
foreach (['unbegrenzt', '0', '', 'abc', '7', '12abc'] as $bad) { [, $b] = $http('/live.php', ['act' => 'open', 'hours' => $bad, 'rules' => '1', '_csrf' => $csrf], 'a'); t(str_contains($b, 'Bitte eine Dauer wählen') && !is_file("$tmp/run/web/soll"), "Formularwert „{$bad}“ abgewiesen"); }
foreach (['r' => $R, 'o' => $O] as $jar => $uid) { $http('/__login?uid=' . $uid, null, $jar); }
[, $b] = $http('/live.php', null, 'r');
t(str_contains($b, 'name="hours"') && !preg_match('/unbegrenzt/i', $b), 'RootAdmin: kein „Unbegrenzt“ im HTML');
[, $b] = $http('/live.php', null, 'o');
t(str_contains($b, 'value="unbegrenzt"') && str_contains($b, '<span>Unbegrenzt</span>'), 'Besitzerin: „Unbegrenzt“ wählbar');
preg_match('/name="csrf-token" content="([^"]+)"/', $b, $m);
[$c] = $http('/live.php', ['act' => 'open', 'hours' => 'unbegrenzt', 'rules' => '1', '_csrf' => $m[1] ?? ''], 'o');
$w = $server(); [, $b] = $http('/live.php', null, 'o');
t(!str_contains($http('/live.php', null, 'a')[1], 'Fester Stream') && !str_contains($http('/live.php', null, 'r')[1], 'Fester Stream') && !str_contains($http('/live.php')[1], 'Fester Stream') && str_contains($b, 'Festen Schlüssel erzeugen'), 'Karte „Fester Stream-Schlüssel“ nur in ihrem HTML');
preg_match('/name="csrf-token" content="([^"]+)"/', $b, $fm);
[$c302] = $http('/live.php', ['act' => 'fest_neu', '_csrf' => $fm[1] ?? ''], 'o');
$rq = glive_fest_request_raw(); $pk = 'Seite' . bin2hex(random_bytes(20));
file_put_contents("$tmp/run/web/fest-neu", "{$rq['id']} $pk\n"); file_put_contents("$tmp/run/fest-ergebnis", "{$rq['id']} neu\n");
[, $b2] = $http('/live.php', null, 'o');
t($c302 === 302 && str_contains($b2, 'Neuen Schlüssel einmal anzeigen') && !str_contains($b2, $pk), 'bereit: Knopf, noch kein Schlüssel');
preg_match('/name="csrf-token" content="([^"]+)"/', $b2, $fm);
[, $b3, $h3] = $http('/live.php', ['act' => 'fest_zeigen', '_csrf' => $fm[1] ?? ''], 'o');
[, $b4] = $http('/live.php', null, 'o');
t(str_contains($b3, $pk) && str_contains($h3, 'no-store') && str_contains($b3, 'data-still="1"') && !str_contains($b4, $pk), 'einmal angezeigt (no-store), danach nie wieder');
t($c === 302 && str_ends_with($w, ' unbegrenzt') && str_contains($b, '<b>unbegrenzt</b>') && !str_contains($b, 'Restzeit'), 'Besitzerin: offen, Anzeige „unbegrenzt“');
$http('/live.php', ['act' => 'close', '_csrf' => preg_match('/name="csrf-token" content="([^"]+)"/', $b, $m) ? $m[1] : ''], 'o'); $server();
[$c] = $http('/live.php', ['act' => 'open', 'hours' => '2', 'rules' => '1'], 'a');
t($c === 403 && !is_file("$tmp/run/web/soll"), 'ohne CSRF-Token abgewiesen');
[$c, $b] = $http('/live.php', ['act' => 'open', 'hours' => '2', '_csrf' => $csrf], 'a');
t(str_contains($b, 'Regeln bestätigen') && !is_file("$tmp/run/web/soll"), 'ohne bestätigte Regeln kein Fenster');
[$c] = $http('/live.php', ['act' => 'open', 'hours' => '2', 'rules' => '1', 'title' => '<b>Abend</b>', '_csrf' => $csrf], 'a');
t($c === 302 && is_file("$tmp/run/web/soll"), 'Fenster angefordert (Weiterleitung)');
$server();
[$c, $b] = $http('/live.php', null, 'a');
t(str_contains($b, 'Restzeit:') && preg_match('/data-rest="(\d+)">/', $b, $rm) === 1 && $rm[1] > 7000 && $rm[1] <= 7200, 'offen mit Ende: Restzeit, läuft mit (Sekunden für das Skript)');
t(str_contains($b, 'Stream-Schlüssel anzeigen') && str_contains($b, 'rtmps://live.example.org:1936/live') && !preg_match('/id="lv-key"/', $b), 'offen: OBS-Adresse, Schlüssel erst auf Knopfdruck');
[$c, $b, $h] = $http('/live.php', ['act' => 'key', '_csrf' => $csrf], 'a');
preg_match('/id="lv-key" readonly value="([A-Za-z0-9]{40})"/', $b, $m); $key = $m[1] ?? '';
t($key !== '' && str_contains($h, 'no-store') && str_contains($b, 'data-still="1"'), 'Schlüssel in genau dieser Antwort (nicht zwischenspeichern, nicht neu laden)');
[$c, $b] = $http('/live.php', null, 'a');
t($key !== '' && !str_contains($b, $key), 'nach dem Neuladen nicht mehr sichtbar');
[$c, $b] = $http('/live.php');
t(str_contains($b, 'Gerade ist nichts live') && !str_contains($b, 'Abend'), 'Fenster offen, aber kein Bild: für alle noch „nichts live“, kein Titel');
touch("$tmp/online"); $flush();
[$c, $b] = $http('/live.php');
t(str_contains($b, 'Jetzt live') && str_contains($b, '<video') && str_contains($b, '&lt;b&gt;Abend') && str_contains($b, 'Anna') && str_contains($b, 'hls.min.js') && str_contains($b, 'Melden'), 'live: Player, Titel (maskiert), Person, Melden');
[, $j] = $http('/live.php?s=1');
t(str_starts_with((string)(json_decode($j, true)['s'] ?? ''), '1:') && !str_contains($j, (string)glive_state()['id']), 'Stand als Kurzzeichen, ohne Fenster-Kennung');
[$c, $b] = $http('/live.php', ['act' => 'report', 'reason' => 'spam', 'note' => 'x'], 'g', false);
t($c === 403, 'Melden ohne Herkunft abgewiesen');
[$c, $b] = $http('/live.php', ['act' => 'report', 'reason' => 'spam', 'note' => 'x']);
t($c === 200 && str_contains($b, 'bei der Moderation'), 'Gast meldet über die Seite');
proc_terminate($proc); proc_close($proc);

$out = is_file($log) ? (string)file_get_contents($log) : '';
$out .= is_file("$tmp/server.log") ? (string)file_get_contents("$tmp/server.log") : '';
t(!preg_match('/PHP (Warning|Notice|Fatal|Deprecated|Parse)/i', $out) && strpos($out, $PW) === false, 'keine PHP-Meldungen, Passwort in keinem Protokoll ' . (preg_match('/PHP [^\n]*/', $out, $m) ? $m[0] : ''));
$o = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/ghostlive.php') . ' pruefen ../x 2>/dev/null', $o, $rc);
t($rc === 2, 'Prüfprogramm: ungültige Kennung abgelehnt');

rmrf($tmp);
ob_end_flush();
echo "\nghostlive_test: " . ($n - $fails) . " ok, $fails Fehler\n";
exit($fails ? 1 : 0);
