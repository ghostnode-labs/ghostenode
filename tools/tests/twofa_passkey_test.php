<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 2FA-Hebel-Stufe „passkey“ (inc/core/twofa.php; Besitzerin 2026-12-13 „Windows-Hello-PIN oder 2FA-Key only“):
 * Admin-Zentrale nur nach frischer WebAuthn-Bestätigung MIT Prüfung am Gerät (UV-Flag Pflicht), Code aus der App und Passwort zählen nicht,
 * Leerlauf-Neuprüfung, Einschalten nur mit eigenem Passkey (kein Aussperren), Konten ohne Passkey nur „Mein Konto“, fester Boden mit Passkey,
 * Notfall nur als root (tools/login.php 2fa-hebel-zuruecksetzen). Nur Testkonten, Test-Authenticator (tools/tests/lib/wa_testauth.php), kein Netz.
 *   php tools/tests/twofa_passkey_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/twofa_passkey_test.php (MySQL/MariaDB-Testdatenbank)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gntp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/freigabe.php';
require_once $root . '/inc/admin/roles_tab.php';
require_once __DIR__ . '/lib/wa_testauth.php';
require_once __DIR__ . '/_csrf.php';
ob_start();
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
$tag = bin2hex(random_bytes(3));
$pw = 'Test-Passwort-123!';
$SEC = 'JBSWY3DPEHPK3PXP';
foreach (['twofa_roles', 'twofa_perms', 'twofa_owner_nologin', 'twofa_owner_passkey', 'twofa_pk_idle', 'webauthn_rp_id', 'pw_admin_2fa'] as $k) set_setting($k, '');
$O = 'http://localhost';
$audits = fn(string $action) => (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE action = ' . $db->quote($action))->fetchColumn();
$tfa = function (int $uid) use ($db, $SEC) { $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([crypto_encrypt('totp', $SEC), $uid]); };
$code = function (int $uid, int $d = 0) use ($SEC) { set_setting('totp_last_' . $uid, '0'); return totp_code($SEC, intdiv(time(), 30) + $d); };
$login = function (int $uid, array $factors) { $x = user_load($uid); $_SESSION = ['auth' => ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false), 'factors' => $factors]]; return current_user(true); };
$fresh = function (array $u) { test_2fa_session((int)$u['id']); };
$reg = function (array $u, WatAuth $a) use ($O) { $opt = webauthn_reg_options($u); return webauthn_reg_finish($u, $a->reg($opt['rp']['id'], pk_b64u_dec($opt['challenge']), $O), 'Test'); };
/** so wie webauthn.php?a=stepup_*: Stufe „passkey“ → Modus uvstep (UV Pflicht) und Vermerk twofa_pk_mark */
$prove = function (array $u, WatAuth $a, bool $uv) use ($O) {
    $mode = twofa_level($u) === 'passkey' ? 'uvstep' : 'stepup';
    $opt = webauthn_login_options($mode, (int)$u['id']);
    [$uu, $row] = webauthn_login_finish($mode, $a->get($opt['rpId'], pk_b64u_dec($opt['challenge']), $O, $uv), (int)$u['id']);
    webauthn_proof_add((int)$uu['id'], webauthn_kind($row));
    if ($mode === 'uvstep') twofa_pk_mark($uu);
    return $opt;
};

// ---------- Konten
$owner = auth_account();
if (!$owner) { auth_create('tpown' . $tag, $pw, 1, 'Besitzerin'); $owner = auth_account(); }
$OWN = (int)$owner['id']; $ownName = (string)$owner['username']; $tfa($OWN);
$db->prepare('INSERT INTO roles (name, kind, position) VALUES (?, ?, ?)')->execute(['TpT' . $tag, 'normal', 30]); $RP = (int)$db->lastInsertId();
foreach (['admin.access', 'announce.manage'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$RP, $p]);
$Q = auth_create('tpq' . $tag, $pw, $RP); $tfa($Q);   // Rolle mit „passkey“, aber ohne Passkey
t($OWN > 0 && roles_is_owner(user_load($OWN)), 'Testaufbau (' . $engine . ')');

// ---------- 1. Einschalten nur mit eigenem Passkey (kein Aussperren)
$mO = $login($OWN, ['password', 'totp']); $fresh($mO);
t(throws(fn() => twofa_request($mO, 'besitzerin-passkey an'), '/mindestens einem/') && !twofa_is_owner_passkey(user_load($OWN)), 'ohne eingetragenen Passkey: „nur Passkey“ abgelehnt');
$db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$OWN, $RP]);
t(throws(fn() => twofa_request($mO, 'rolle ' . $RP . ' passkey'), '/mindestens einem/') && twofa_role_map() === [], 'eigene Rolle auf „passkey“ ohne eigenen Passkey: abgelehnt');
$db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$OWN, $RP]);
$KA = new WatAuth(); $KB = new WatAuth();
$reg(user_load($OWN), $KA);
$fresh($mO);
$g0 = $audits('2FA-Hebel geändert');
twofa_request($mO, 'besitzerin-passkey an');
t(twofa_is_owner_passkey(user_load($OWN)) && twofa_level(user_load($OWN)) === 'passkey' && $audits('2FA-Hebel geändert') === $g0 + 1, 'mit Passkey: „nur Passkey“ an (Schutz steigt → sofort, protokolliert)');
set_setting('twofa_owner_nologin', (string)$OWN);
t(twofa_level(user_load($OWN)) === 'passkey' && user_2fa_required(user_load($OWN)), 'stärkste Stufe: Schalter „ohne 2FA“ senkt „passkey“ nicht; 2FA bleibt Pflicht');
set_setting('twofa_owner_nologin', '');
$h = admin_twofa_card(user_load($OWN));
t(str_contains($h, 'value="passkey"') && str_contains($h, 'value="tf_idle"') && str_contains($h, '2fa-hebel-zuruecksetzen'), 'Karte: Stufe „Nur Passkey/Schlüssel“ wählbar, Leerlauf, Notfall-Hinweis');

// ---------- 2. Admin-Zentrale: Passkey mit Prüfung am Gerät Pflicht
$mO = $login($OWN, ['password', 'totp']);
t(twofa_admin_gate($mO, 'overview', '') === 'gate' && twofa_admin_gate($mO, 'account', '') === 'gate' && twofa_admin_gate($mO, '', 'announce_save') === 'gate', 'Anmeldung mit Passwort + Code: Zentrale (auch Mein Konto, auch Aktionen) gesperrt');
t(twofa_admin_gate($mO, '', 'logout') === '' && twofa_admin_gate($mO, '', 'preview_end') === '', 'Abmelden und Vorschau beenden gehen immer');
t(throws(fn() => sv_stepup($mO, $pw, $code($OWN)), '/Code aus der App zählt/') && twofa_admin_gate($mO, 'overview', '') === 'gate', 'Code aus der App wird auf Stufe „passkey“ nicht angenommen (auch nicht für den festen Boden)');
auth_clear_fails(); auth_account_clear($ownName);
$opt = webauthn_login_options('uvstep', $OWN);
t(($opt['userVerification'] ?? '') === 'required', 'Bestätigung fordert userVerification = required (Windows Hello PIN/Biometrie, Schlüssel mit PIN)');
t(throws(fn() => $prove($mO, $KA, false), '/Prüfung am Gerät/') && twofa_admin_gate($mO, 'overview', '') === 'gate', 'Passkey ohne UV-Flag (nur Berührung): abgelehnt, Zentrale bleibt zu');
auth_clear_fails(); auth_account_clear($ownName);
$prove($mO, $KA, true);
t(twofa_admin_gate($mO, 'overview', '') === '' && twofa_session_proved($mO), 'Passkey mit Prüfung am Gerät: Zentrale offen, Anmeldung gilt als 2FA-bewiesen');
// Leerlauf (seit 2026-12-13 über die Sperre, inc/core/twofa_lock.php: Standard 60 Minuten, sperrt statt abzumelden)
$_SESSION['gn_lock']['last'] = time() - 59 * 60;
t(twofa_admin_gate($mO, 'overview', '') === '' && twofa_pk_idle() === 60, 'innerhalb von 60 Minuten (Standard): offen');
$_SESSION['gn_lock']['last'] = time() - 61 * 60;
t(twofa_admin_gate($mO, 'overview', '') === 'gate' && !isset($_SESSION['pk_uv']) && !empty($_SESSION['gn_lock']['locked']) && !empty($_SESSION['auth']['uid']),
    'nach 60 Minuten ohne Aktivität: Sitzung gesperrt (nicht abgemeldet), Passkey-Bestätigung verworfen');
$mO2 = $login($OWN, ['password', 'totp']); $fresh($mO2);   // (Anmeldung neu, frisch bestätigt – für die Leerlauf-Einstellung)
$_SESSION['pk_uv'] = ['uid' => $OWN, 'at' => time(), 'seen' => time()];
twofa_request($mO2, 'leerlauf 10');
t(twofa_pk_idle() === 10 && throws(fn() => twofa_request($mO2, 'leerlauf 3')) && throws(fn() => twofa_request($mO2, 'leerlauf 200')), 'Leerlauf einstellbar (5–120 Minuten), kürzer gilt sofort');
$_SESSION['gn_lock'] = ['uid' => $OWN, 'last' => time() - 11 * 60, 'locked' => 0, 'at' => 0, 'tries' => 0, 'try_at' => 0];
t(twofa_admin_gate($mO2, 'overview', '') === 'gate' && twofa_lock_eval($mO2)['locked'], 'Leerlauf 10 Minuten: nach 11 Minuten gesperrt, neu bestätigen');
// fester Boden mit Passkey
$mO = $login($OWN, ['password']);
t(throws(fn() => sv_stepup($mO, $pw, '', true)) && !twofa_fresh_ok($mO), 'fester Boden: Passwort ohne Passkey-Bestätigung reicht nicht');
$prove($mO, $KA, true);
$msg = sv_stepup($mO, $pw, '', true);
t(twofa_fresh_ok($mO) && str_contains($msg, 'Bestätigt'), 'fester Boden: Passwort + Passkey mit Prüfung am Gerät → frisch bestätigt');
t(!str_contains(sv_stepup_fields(user_load($OWN)), 'name="code"') && str_contains(sv_stepup_fields(user_load($OWN)), 'data-wa-prove'), 'Bestätigungs-Felder auf Stufe „passkey“: kein Code-Feld, nur Passkey');

// ---------- 3. Rolle „passkey“: Konto ohne Passkey nur „Mein Konto“ (kein Aussperren), mit Passkey wie oben
$mO = $login($OWN, ['password', 'totp']); $fresh($mO);
twofa_request($mO, 'rolle ' . $RP . ' passkey');
$mQ = $login($Q, ['password', 'totp']);
t(twofa_role_map()[$RP] === 'passkey' && twofa_level($mQ) === 'passkey', 'Rolle auf „passkey“ (Schutz steigt: sofort)');
t(twofa_admin_gate($mQ, 'account', '') === '' && twofa_admin_gate($mQ, '', 'wa_rename') === '' && twofa_admin_gate($mQ, 'overview', '') === 'setup' && twofa_admin_gate($mQ, '', 'announce_save') === 'setup',
    'ohne Passkey: „Mein Konto“ zum Einrichten offen, alles andere zeigt „erst Passkey einrichten“');
$KQ = new WatAuth(); $reg(user_load($Q), $KQ);
t(twofa_admin_gate($mQ, 'account', '') === 'gate', 'mit eingetragenem Passkey: auch „Mein Konto“ erst nach Bestätigung');
// Review 2026-12-13: Einrichtungs-Modus (noch kein Passkey) lässt per GET nur die reine Ansicht „Mein Konto“ durch – keine Neben-Ausgänge
$mQ2 = $login($S2 = auth_create('tpq2' . $tag, $pw, $RP), ['password', 'totp']);
$_GET = ['tab' => 'account', 'sv_procs' => '1'];
$g1 = twofa_admin_gate($mQ2, 'account', '');
$_GET = ['tab' => 'account', 'idc_img' => 'x'];
$g2 = twofa_admin_gate($mQ2, 'account', '');
$_GET = ['tab' => 'account', 'msg' => 'x'];
$g3 = twofa_admin_gate($mQ2, 'account', '');
$_GET = [];
t($g1 === 'setup' && $g2 === 'setup' && $g3 === '', 'Einrichtungs-Modus: „Mein Konto“ ja, Prozessliste/Ausweis-Bilder über ?tab=account nein');
// Review 2026-12-13 (hoch): Stufe „passkey“ mit Passkey – einen WEITEREN Passkey eintragen nur nach frischer Passkey-Bestätigung mit UV,
// nie mit Passwort oder Code (sonst: Passwort + Code → eigener Passkey → Tor offen)
$mQ = $login($Q, ['password', 'totp']);
t(!webauthn_reauth_ok(user_load($Q), $pw, false) && !webauthn_reauth_ok(user_load($Q), $code($Q), false), 'Stufe „passkey“: Passwort bzw. Code reichen nicht, um einen Passkey hinzuzufügen');
webauthn_proof_add($Q, 'passkey'); unset($_SESSION['pk_uv']);
t(!webauthn_reauth_ok(user_load($Q), '', true), '… auch eine Bestätigung ohne Prüfung am Gerät (kein uvstep) nicht');
auth_clear_fails(); auth_account_clear('tpq' . $tag);
$prove($mQ, $KQ, true);
t(webauthn_reauth_ok(user_load($Q), '', true) && !webauthn_reauth_ok(user_load($Q), '', true), '… nur frischer Passkey mit UV (einmalig)');
// Senken (passkey → login) mit Freigabe-Gerät nur als Anfrage
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'approvers' => ['state' => 'an', 'count' => 1, 'fps' => [str_repeat('a', 64)]]]));
$mO = $login($OWN, ['password', 'totp']); $fresh($mO);
$m = twofa_request($mO, 'rolle ' . $RP . ' login');
t(twofa_role_map()[$RP] === 'passkey' && str_contains($m, 'Admin-App'), 'Senken von „passkey“: mit Freigabe-Gerät nur über die Geräte-Freigabe');
$m = twofa_request($mO, 'besitzerin-passkey aus');
t(twofa_is_owner_passkey(user_load($OWN)) && str_contains($m, 'Admin-App'), 'eigenen Passkey-Hebel ausschalten: ebenfalls nur mit Geräte-Freigabe');
@unlink(SV_DIR . '/status.json');

// ---------- 4. Notfall nur als root (Kommandozeile), nie über das Web
$db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$OWN, $RP]);
set_setting('twofa_owner_nologin', (string)$OWN);
$cli = $tmp . '/cli.php';
file_put_contents($tmp . '/cfg.json', json_encode($GLOBALS['__db_cfg'] ?? null));
file_put_contents($cli, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' $argv = ["login.php", "2fa-hebel-zuruecksetzen"]; require ' . var_export($root . '/tools/login.php', true) . ';');
$r0 = $audits('2FA-Hebel: Notfall-Rücksetzung (root, Server)');
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($cli) . ' 2>&1');
setting_cache_reset_for_test();
t(str_contains($out, 'zurückgesetzt') && setting_db('twofa_owner_passkey') === '' && setting_db('twofa_owner_nologin') === '' && (json_decode(setting_db('twofa_roles'), true)[$RP] ?? '') === 'login',
    'root: ghostnode login 2fa-hebel-zuruecksetzen → „nur Passkey“ aus, „ohne 2FA“ aus, ihre Passkey-Rolle → 2FA beim Anmelden');
t($audits('2FA-Hebel: Notfall-Rücksetzung (root, Server)') === $r0 + 1, 'Notfall-Rücksetzung steht im Audit-Log (security, root)');
t(!str_contains((string)file_get_contents($root . '/admin.php'), 'twofa_root_reset') && !str_contains((string)file_get_contents($root . '/inc/admin/roles_tab.php'), 'twofa_root_reset')
    && preg_match('/function twofa_root_reset\(\): array \{\s*if \(PHP_SAPI !== \'cli\'\) throw/', (string)file_get_contents($root . '/inc/core/twofa.php')) === 1,
    'kein Web-Weg: Zentrale ruft die Rücksetzung nie auf, sie läuft nur auf der Kommandozeile');

// ---------- 5. HTTP: webauthn.php fordert UV, die Zentrale öffnet erst danach
set_setting('twofa_owner_passkey', (string)$OWN); set_setting('twofa_owner_nologin', '');
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 13))); $_SESSION["auth"]["factors"] = ["password", "totp"]; echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["webauthn.php", "admin.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$HO = 'http://localhost:' . $port;
$req = function (string $path, string $jar, $post = null, array $hdr = []) use ($HO, $port): array {
    $hdr = array_merge(['Origin: ' . $HO], $hdr, test_csrf_hdr($jar));
    $ch = curl_init($HO . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1'],
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $c, 'head' => urldecode(substr($r, 0, $hs)), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
};
try {
    $jar = $tmp . '/jar_own'; @unlink($jar); $req('/__testlogin/' . $OWN, $jar);
    $r = $req('/admin.php?tab=overview', $jar);
    t($r['code'] === 200 && str_contains($r['body'], 'Weiter zur Zentrale') && str_contains($r['body'], 'data-wa-prove') && !str_contains($r['body'], 'announce_save'), 'HTTP: Zentrale zeigt nur das Passkey-Tor (nichts von der Zentrale)');
    $r = $req('/admin.php', $jar, ['tab' => 'overview', 'action' => 'announce_save', 'text' => 'TP ' . $tag, 'level' => 'info']);
    t($r['code'] === 302 && !str_contains((string)setting_db('announcement'), 'TP ' . $tag), 'HTTP: Aktion ohne Passkey-Bestätigung abgelehnt, nichts gespeichert');
    $j = ['Content-Type: application/json'];
    $r = $req('/webauthn.php?a=stepup_options', $jar, json_encode([]), $j);
    $o = $r['json']['options'] ?? [];
    t(($o['userVerification'] ?? '') === 'required', 'HTTP: webauthn.php fordert für diese Stufe userVerification = required');
    $r = $req('/webauthn.php?a=stepup_finish', $jar, json_encode(['credential' => $KA->get('localhost', (string)pk_b64u_dec($o['challenge'] ?? ''), $HO, false)]), $j);
    $r2 = $req('/admin.php?tab=overview', $jar);
    t(!empty($r['json']['error']) && str_contains($r2['body'], 'Weiter zur Zentrale'), 'HTTP: Bestätigung ohne UV-Flag abgelehnt, Tor bleibt');
    $r = $req('/webauthn.php?a=stepup_options', $jar, json_encode([]), $j); $o = $r['json']['options'] ?? [];
    $r = $req('/webauthn.php?a=stepup_finish', $jar, json_encode(['credential' => $KA->get('localhost', (string)pk_b64u_dec($o['challenge'] ?? ''), $HO, true)]), $j);
    $r2 = $req('/admin.php?tab=overview', $jar);
    t(!empty($r['json']['ok']) && !str_contains($r2['body'], 'Weiter zur Zentrale') && str_contains($r2['body'], 'announce_save'), 'HTTP: Passkey mit PIN/Biometrie → Zentrale offen');
    t($audits('Admin-Zentrale: mit Passkey (PIN/Biometrie) bestätigt') >= 1, 'HTTP: Bestätigung protokolliert');
} finally {
    proc_terminate($proc);
}
if ($fails) echo @file_get_contents($tmp . '/srv.log');

echo ($fails ? "✖ $fails von $n fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);

function setting_db(string $k): string { $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$k]); return (string)$st->fetchColumn(); }
function setting_cache_reset_for_test(): void { $c = &setting_cache(); foreach (array_keys($c) as $k) if (strpos($k, 'twofa_') === 0) $c[$k] = setting_db($k); }
