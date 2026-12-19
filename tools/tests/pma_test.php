<?php
/**
 * Tests für phpMyAdmin über die Anmeldung der Webseite (pma.php, inc/modules/pma.php, Admin → 🗄 Datenbank (phpMyAdmin)) – nur Testdaten,
 * keine echte MariaDB-Installation von phpMyAdmin nötig (Einstellungsdatei, Sitzungsordner und „phpMyAdmin“ liegen in einem Wegwerf-Ordner).
 *   php tools/tests/pma_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/pma_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Geprüft: Recht database.admin (nur Administratoren von selbst), 403 ohne Recht, Zwei-Faktor immer Pflicht (auch bei ausgeschalteter Richtlinie; Karte mit Hinweis und gesperrtem „Öffnen“), Herkunft (Origin/Referer
 * fremd oder fehlend) und Formular-Schlüssel, Sitzung mit den Werten aus der Einstellungsdatei (Passwort nie in HTML/Kopfzeilen), Protokoll,
 * Abmelden (phpMyAdmin und Webseite) löscht die Sitzung, SQLite bzw. nicht installiert → Erklär-Karte mit „ghostnode pma“.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();   // Ausgabe puffern: pma_signon() setzt Sitzung/Cookie wie im Webserver (geht nur, solange noch nichts ausgegeben ist)
$tmp = sys_get_temp_dir() . '/gnpma-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
mkdir($tmp . '/sessions', 0700, true);
mkdir($tmp . '/phpmyadmin', 0755, true);
file_put_contents($tmp . '/phpmyadmin/index.php', '<?php echo "fake";');
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;

const T_PASS = 'Test-DB-Passwort-NIE-ZEIGEN-4f7a9c2e1b';
const T_PATH = '/pma-TestPfad0123456789abcdefghijklmn/';
const T_SESS = 'GNPMAtestSitzung0123456789';
$conf = $tmp . '/pma.env';
$write_conf = function (array $over = []) use ($conf, $tmp) {
    $v = array_merge(['PMA_INSTALLED' => '5.2.3', 'PMA_PINNED' => '5.2.3', 'PMA_PREV' => '5.2.2', 'PMA_UPDATED' => '2026-11-29 03:00', 'PMA_PATH' => T_PATH,
        'PMA_SESSION' => T_SESS, 'PMA_SAVE_PATH' => $tmp . '/sessions', 'PMA_DIR' => $tmp . '/phpmyadmin', 'PMA_DB_USER' => 'ghostnode_pma', 'PMA_DB_PASS' => T_PASS,
        'PMA_DB_HOST' => 'localhost', 'PMA_DB_NAME' => 'gntest'], $over);
    $s = ''; foreach ($v as $k => $x) $s .= $k . "='" . $x . "'\n";
    file_put_contents($conf, $s);
};
$write_conf();
putenv('GN_PMA_CONF=' . $conf);   // nie /etc/ghostnode des Testrechners benutzen

require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/server_tab.php';
require __DIR__ . '/../../inc/admin/pma_tab.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$sess_files = fn() => glob($tmp . '/sessions/sess_*') ?: [];
$clear_sess = function () use ($sess_files) { foreach ($sess_files() as $f) @unlink($f); };

// ---------- Recht ----------
t(isset(PERMISSIONS['database.admin']) && in_array('database.admin', role_permissions(1, true), true), 'Recht database.admin existiert, Administratoren haben es automatisch');
$sdb = site_db();
$st = $sdb->prepare("SELECT COUNT(*) FROM role_permissions WHERE permission = ? AND role_id IN (SELECT id FROM roles WHERE name NOT LIKE 'PmaT%')");   // Testrollen früherer MySQL-Läufe ausnehmen $st->execute(['database.admin']);
$cnt = (int)$st->fetchColumn(); $st->closeCursor();   // Cursor schließen (SQLite: sonst alter Lesestand)
t($cnt === 0, 'database.admin ist keiner anderen Rolle von selbst zugewiesen');

// ---------- Einstellungsdatei ----------
$c = pma_conf();
t($c !== null && $c['PMA_DB_PASS'] === T_PASS && $c['PMA_PATH'] === T_PATH && $c['PMA_SESSION'] === T_SESS, 'pma.env wird gelesen (Format von save_kv)');
putenv('GN_PMA_CONF=' . $tmp . '/fehlt.env');
t(pma_conf() === null, 'fehlende Einstellungsdatei → nicht eingerichtet');
file_put_contents($tmp . '/bad.env', "PMA_PATH='/admin.php'\nPMA_SESSION='GHOSTNODE'\nPMA_SAVE_PATH='../x'\nPMA_DB_USER='root'\nPMA_DB_PASS='x'\n");
putenv('GN_PMA_CONF=' . $tmp . '/bad.env');
t(pma_conf() === null, 'ungültige Werte (Pfad, Sitzungsname = GHOSTNODE, „..“) → abgelehnt');
putenv('GN_PMA_CONF=' . $conf);

// ---------- Prüfung des Kontos (2FA, Vorschau, Passwortwechsel) ----------
$base = ['id' => 1, 'username' => 'x', 'permissions' => ['admin.access', 'database.admin'], 'totp_secret' => '', 'must_change_pw' => 0];
set_setting('pw_admin_2fa', '0');
t(str_contains((string)pma_denied_reason($base), 'Zwei-Faktor'), 'ohne 2FA: verweigert – auch wenn die Richtlinie „2FA für Admins“ aus ist');
t(pma_denied_reason(['totp_secret' => 'JBSWY3DPEHPK3PXP'] + $base) === null, 'mit Recht und mit 2FA: erlaubt (Richtlinie aus)');
$base['totp_secret'] = 'JBSWY3DPEHPK3PXP';   // folgende Prüfungen: Konto hat 2FA
t(str_contains((string)pma_denied_reason(['permissions' => ['admin.access']] + $base), 'Recht'), 'ohne database.admin: verweigert');
t(str_contains((string)pma_denied_reason(['preview' => ['role' => 'X']] + $base), 'Ansicht als Rolle'), '„Ansicht als Rolle“: verweigert');
t(str_contains((string)pma_denied_reason(['must_change_pw' => 1] + $base), 'Passwort'), 'offener Passwortwechsel: verweigert');
set_setting('pw_admin_2fa', '1');
t(str_contains((string)pma_denied_reason(['totp_secret' => ''] + $base), 'Zwei-Faktor'), 'Richtlinie „2FA für Admins“: ohne 2FA verweigert');
t(pma_denied_reason(['totp_secret' => 'JBSWY3DPEHPK3PXP'] + $base) === null, 'Richtlinie „2FA für Admins“: mit 2FA erlaubt');
set_setting('pw_admin_2fa', '0');
t(pma_denied_reason(null) !== null, 'nicht angemeldet: verweigert');

// ---------- Herkunft ----------
$_SERVER['HTTP_HOST'] = 'site.test';
unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER']);
t(!pma_origin_ok(), 'Herkunft fehlt (weder Origin noch Referer) → abgelehnt (strenger als guard_post)');
$_SERVER['HTTP_ORIGIN'] = 'https://boese.example'; t(!pma_origin_ok(), 'fremder Origin → abgelehnt');
$_SERVER['HTTP_ORIGIN'] = 'https://site.test.boese.example'; t(!pma_origin_ok(), 'Origin mit eigener Domain als Teil → abgelehnt');
$_SERVER['HTTP_ORIGIN'] = 'https://site.test'; t(pma_origin_ok(), 'eigener Origin → erlaubt');
unset($_SERVER['HTTP_ORIGIN']); $_SERVER['HTTP_REFERER'] = 'https://site.test/admin.php?tab=pma'; t(pma_origin_ok(), 'eigener Referer → erlaubt');
unset($_SERVER['HTTP_REFERER']);

// ---------- Sitzung für phpMyAdmin direkt (beide Datenbanken) ----------
ob_start();
$path = pma_signon(['id' => 7, 'username' => 'tester'] + $base, pma_conf());
$out = ob_get_clean();
$files = $sess_files();
$raw = $files ? (string)file_get_contents($files[0]) : '';
t($path === T_PATH && count($files) === 1, 'pma_signon: geheimer Pfad zurück, genau eine Sitzungsdatei im Sitzungsordner');
t(str_contains($raw, 'PMA_single_signon_user|s:13:"ghostnode_pma"') && str_contains($raw, 'PMA_single_signon_password|s:' . strlen(T_PASS) . ':"' . T_PASS . '"')
    && str_contains($raw, 'PMA_single_signon_host|s:9:"localhost"') && preg_match('/gn_exp\|i:(\d+);/', $raw, $m) && (int)$m[1] > time() + 7 * 3600, 'Sitzung: Benutzer, Passwort, Host aus pma.env + Ablauf (8 h)');
t($out === '' && session_status() !== PHP_SESSION_ACTIVE && session_name() !== T_SESS, 'pma_signon gibt nichts aus, Sitzungsname danach wieder der alte');
$_COOKIE[T_SESS] = substr(basename($files[0] ?? 'sess_'), 5);
t(pma_signon_end() && !$sess_files(), 'pma_signon_end: Sitzungsdatei gelöscht');
$_COOKIE[T_SESS] = '../../data/config'; t(pma_signon_end() === true && is_dir($tmp . '/data'), 'pma_signon_end: unsichere Sitzungs-ID wird nicht als Pfad benutzt');

// ---------- Karte im Admin: SQLite / nicht installiert / bereit ----------
$GLOBALS['__db_driver_override'] = 'sqlite';
ob_start(); admin_pma_view(); $html = ob_get_clean();
t(str_contains($html, 'gibt es nur mit MariaDB/MySQL') && str_contains($html, 'ghostnode pma update') && !str_contains($html, 'action="pma.php"'), 'SQLite: Erklär-Karte mit „ghostnode pma update“, kein Öffnen-Knopf');
$GLOBALS['__db_driver_override'] = 'mysql';
putenv('GN_PMA_CONF=' . $tmp . '/fehlt2.env');
ob_start(); admin_pma_view(); $html = ob_get_clean();
t(str_contains($html, 'nicht eingerichtet') && str_contains($html, 'ghostnode pma update') && !str_contains($html, 'action="pma.php"'), 'MySQL ohne Installation: Erklär-Karte');
putenv('GN_PMA_CONF=' . $conf);
t(pma_status()['state'] === 'ready' && !isset(pma_status()['pass']), 'MySQL mit Installation: bereit (ohne Passwort im Status)');
unset($GLOBALS['__db_driver_override']);

// ---------- HTTP: eingebauter PHP-Server, gleiche Datenbank ----------
$mkrole = function (array $perms) use ($sdb) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PmaT' . bin2hex(random_bytes(3))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UA = ['dba' => auth_create('dba' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'database.admin']), 'Dba'),
       'adm' => auth_create('adm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'database.manage', 'system.manage']), 'Adm')];
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testtoken/") === 0) { require "inc/core/pages.php"; auth_session(); $_SESSION["pma_csrf"] = substr($_SERVER["REQUEST_URI"], 13); echo "ok"; exit; }'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__teststepup") === 0) { require "inc/core/pages.php"; auth_session(); $_SESSION["sv_stepup"] = ["uid" => (int)($_SESSION["auth"]["uid"] ?? 0), "until" => time() + 300]; echo "ok"; exit; }'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/pma.php") === 0) { require "pma.php"; exit; } require "admin.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), ['GN_PMA_CONF' => $conf]);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($UA, $tmp) { $jar = $tmp . '/jar_' . $k; @unlink($jar); req('/__testlogin/' . $UA[$k], $jar); return $jar; };
$settok = function (string $jar, string $t) { req('/__testtoken/' . $t, $jar); return $t; };
$token = function (string $jar): string { $r = req('/admin.php?tab=pma', $jar); return preg_match('/name="pma_token" value="([0-9a-f]+)"/', $r['body'], $m) ? $m[1] : ''; };
$same = ['Origin: http://127.0.0.1:' . $port];
$audit_has = function (string $action, string $user) use ($sdb): bool {
    $st = $sdb->prepare('SELECT ip FROM audit_log WHERE action = ? AND username = ? ORDER BY id DESC LIMIT 1'); $st->execute([$action, $user]);
    $r = $st->fetchAll(PDO::FETCH_COLUMN); return ($r[0] ?? null) === '127.0.0.1';
};
$uname = fn(string $k) => (string)user_load($UA[$k])['username'];
$leak = fn(array $r) => str_contains($r['head'] . $r['body'], T_PASS);
try {
    $clear_sess();
    $r = req('/pma.php', '', ['action' => 'open'], $same);
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next=') && !$sess_files(), 'ohne Anmeldung: zur Anmeldung, keine Sitzung');
    $r = req('/pma.php');
    t($r['code'] === 302 && preg_match('#Location: admin\.php\?tab=pma\s#', $r['head']) && !$sess_files(), 'GET pma.php (SignonURL): zurück zur Karte, nie automatisch angemeldet');

    $ja = $login('adm');
    $r = req('/admin.php?tab=pma', $ja);
    t(!str_contains($r['body'], 'tab=pma"') && !str_contains($r['body'], 'name="pma_token"'), 'ohne database.admin: Eintrag in der Seitenleiste unsichtbar, keine Karte');
    $ta = $settok($ja, bin2hex(random_bytes(16)));
    $r = req('/pma.php', $ja, ['action' => 'open', 'pma_token' => $ta], $same);
    t($r['code'] === 403 && str_contains($r['body'], 'Recht') && !$sess_files() && $audit_has('phpMyAdmin verweigert', $uname('adm')), 'ohne database.admin (gültiger Schlüssel): 403, keine Sitzung, Protokoll');

    $jd = $login('dba');
    $r = req('/admin.php?tab=pma', $jd);
    $tok = $token($jd);
    t($r['code'] === 200 && str_contains($r['body'], 'tab=pma"') && str_contains($r['body'], 'Datenbank (phpMyAdmin)'), 'mit database.admin: Eintrag „Datenbank (phpMyAdmin)“ sichtbar');
    t(!$leak($r) && !str_contains($r['body'], T_PATH) && !str_contains($r['body'], T_SESS), 'Karte zeigt weder Passwort noch geheimen Pfad noch Sitzungsnamen');
    if (db_is_mysql()) t($tok === '' && str_contains($r['body'], 'ghostnode_pma') && str_contains($r['body'], '5.2.3') && str_contains($r['body'], ' disabled aria-disabled="true"'), 'Karte: Version, DB-Benutzer; ohne 2FA „Öffnen“ gesperrt');
    else t(str_contains($r['body'], 'gibt es nur mit MariaDB/MySQL') && $tok === '', 'SQLite: Erklär-Karte statt Öffnen');

    if ($tok === '') $tok = $settok($jd, bin2hex(random_bytes(16)));   // SQLite: Karte ohne Formular → Schlüssel für die Prüfungen setzen
    $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok ?: 'x'], ['Origin: https://boese.example']);
    t($r['code'] === 403 && !$sess_files() && $audit_has('phpMyAdmin verweigert', $uname('dba')), 'fremde Herkunft (Origin): 403 + Protokoll');
    $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok ?: 'x'], ['Referer: https://boese.example/x']);
    t($r['code'] === 403 && !$sess_files(), 'fremde Herkunft (Referer): 403');
    $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok ?: 'x']);
    t($r['code'] === 403 && !$sess_files(), 'Herkunft fehlt: 403');
    $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => 'falsch'], $same);
    t($r['code'] === 403 && !$sess_files(), 'falscher Formular-Schlüssel (CSRF): 403');

    if (db_is_mysql()) {
        set_setting('pw_admin_2fa', '0');
        $r = req('/admin.php?tab=pma', $jd);
        t(str_contains($r['body'], 'nur mit Zwei-Faktor') && str_contains($r['body'], 'tab=account#tfa') && preg_match('/<button type="button" class="btn btn-gold btn-lg" disabled/', $r['body']) && !str_contains($r['body'], 'action="pma.php"'), 'ohne 2FA: Karte mit Hinweis + Link, „Öffnen“ gesperrt');
        $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok], $same);
        t($r['code'] === 403 && str_contains($r['body'], 'Zwei-Faktor') && !$sess_files(), 'ohne 2FA (Richtlinie aus): 403, keine Sitzung');
        set_setting('pw_admin_2fa', '1');
        $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok], $same);
        t($r['code'] === 403 && !$sess_files(), 'ohne 2FA (Richtlinie an): 403, keine Sitzung');
        $sdb->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$UA['dba']]);
        // 🧱 fester Boden (2FA-Hebel, inc/core/twofa.php): mit 2FA zusätzlich frisch Passwort + 2FA bestätigen
        $r = req('/admin.php?tab=pma', $jd);
        t(str_contains($r['body'], 'value="tf_stepup"') && !str_contains($r['body'], 'action="pma.php"'), 'mit 2FA, ohne frische Bestätigung: Karte zeigt Bestätigung statt „Öffnen“');
        $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok], $same);
        t($r['code'] === 302 && str_contains(urldecode($r['head']), 'Passwort und 2FA') && !$sess_files() && $audit_has('phpMyAdmin verweigert', $uname('dba')), 'mit 2FA, ohne frische Bestätigung: abgelehnt, keine Sitzung, Protokoll');
        req('/__teststepup', $jd);
        $r = req('/admin.php?tab=pma', $jd);
        t($token($jd) === $tok && str_contains($r['body'], 'target="_blank"') && !str_contains($r['body'], ' disabled aria-disabled="true"'), 'mit 2FA: „Öffnen“ (neuer Tab) aktiv, gleicher Formular-Schlüssel');
        $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok], $same);
        $files = $sess_files(); $raw = $files ? (string)file_get_contents($files[0]) : '';
        t($r['code'] === 303 && preg_match('#Location: ' . preg_quote(T_PATH, '#') . '\s#', $r['head']) && count($files) === 1, 'mit 2FA: 303 auf den geheimen Pfad, Sitzung geschrieben');
        t(preg_match('/Set-Cookie: ' . T_SESS . '=([0-9a-f]{48});[^\r\n]*path=\/;[^\r\n]*HttpOnly;[^\r\n]*SameSite=Strict/i', $r['head'], $m) && $files && basename($files[0]) === 'sess_' . $m[1], 'Cookie: Sitzungs-ID passt zur Datei, HttpOnly, SameSite=Strict');
        t(str_contains($raw, T_PASS) && str_contains($raw, 'ghostnode_pma') && !$leak($r), 'Passwort nur in der Sitzungsdatei – nie in Antwort oder Kopfzeilen');
        t($audit_has('phpMyAdmin geöffnet', $uname('dba')), 'Protokoll: „phpMyAdmin geöffnet“ mit Benutzer und IP');
        set_setting('pw_admin_2fa', '0');
        $r = req('/pma.php?logout=1', $jd);
        t($r['code'] === 302 && str_contains($r['head'], 'admin.php?tab=pma') && !$sess_files() && $audit_has('phpMyAdmin abgemeldet', $uname('dba')), 'Abmelden in phpMyAdmin (LogoutURL): Sitzung weg, Protokoll, zurück zum Admin');
        req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok], $same);
        $r2 = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok], $same);
        t($r2['code'] === 303 && count($sess_files()) === 1, 'erneut öffnen: alte Sitzung wird ersetzt (immer nur eine)');
        $r = req('/admin.php', $jd, ['action' => 'logout'], $same);
        t(!$sess_files(), 'Abmelden auf der Webseite beendet auch phpMyAdmin');
    } else {
        $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok], $same);
        t($r['code'] === 403 && str_contains($r['body'], 'Zwei-Faktor') && !$sess_files(), 'ohne 2FA (Richtlinie aus): 403, keine Sitzung');
        $sdb->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$UA['dba']]);
        $r = req('/pma.php', $jd, ['action' => 'open', 'pma_token' => $tok], $same);
        t($r['code'] === 302 && str_contains(urldecode($r['head']), 'nutzt SQLite') && !$sess_files() && !$leak($r), 'SQLite: Öffnen → zurück mit Erklärung, keine Sitzung');
    }
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
