<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 Ghost18 E4 Spielzeug im Browser (inc/modules/ghost18toys.php, g18.php, g18api.php act=toys_beat, Tresor-Bereich „toys“).
 * Tor + Einwilligung je Funktion, Not-Aus stoppt Spielzeug für ALLE (auch die Besitzerin), CSP nur auf Spielzeug-Seiten genau mit der
 * gewählten Loopback-Adresse, Einstellungen nur geprüft (Loopback, Port, 0–100 %), ALLES STOPPEN auch ohne Einwilligung, keine Inline-Skripte,
 * Export/Löschen über daten18.php, Wörterbuch hinter dem Tor, Browser-Treiber (node tools/tests/g18_toys_test.js, falls Node da ist). Nur Attrappen.
 *   php tools/tests/ghost18_toys_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ghost18_toys_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gng18t-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true); mkdir($tmp . '/spool', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
define('VPN_JSON_TRUST_TEST', 1);
define('VPN_SPOOL', $tmp . '/spool');
define('VPN_FRONT_FILE', $tmp . '/front.key'); file_put_contents(VPN_FRONT_FILE, bin2hex(random_bytes(32)) . "\n");
$_SERVER['REMOTE_ADDR'] = '203.0.113.51';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/ghost18.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$GLOBALS['__vpn_nomemo'] = 1;

$db->exec('DELETE FROM g18_vault'); $db->exec('DELETE FROM g18_consent'); $db->exec('DELETE FROM g18_optin');

// ---------- Konten (wie ghost18_test.php) ----------
$PW = 'Test-Passwort-123!'; $TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwerte
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('g18town' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $owner]);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['G18T' . $tag]); $R = (int)$db->lastInsertId();
roles_set_perms(user_load($owner), $R, [G18_PERM]);
$mkv = function (int $uid) use ($tag) {
    $va = 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")
        ->execute([$va, 'VR' . $uid, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$totp = fn(int $uid) => $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $uid]);
$A = auth_create('g18ta' . $tag, $PW, $R, 'Anna');  $vaA = $mkv($A); $totp($A);   // alles erfüllt
$B = auth_create('g18tb' . $tag, $PW, $R, 'Ben');   $mkv($B); $totp($B);          // zweites Konto (Trennung)
$N = auth_create('g18tn' . $tag, $PW, $R, 'Nora');  $totp($N);                    // kein Verified 18+
$mkv($owner); $totp($owner);
$as = function (int $uid) { $_SESSION['auth'] = ['uid' => $uid, 'factors' => ['totp'], 'sid' => 'sid' . $uid]; return user_load($uid); };


$noInline = fn(string $h) => !preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $h) && !preg_match('/\son[a-z]+\s*=/i', $h);

// ---------- Bereiche, Tresor-Bereich ----------
t(G18T_SECTIONS === ['toys', 'spiel', 'labor', 'editor', 'extras', 'kreativ'] && !g18t_is('remote') && !g18t_is('overview') && !g18t_is(''), 'Spielzeug-Seiten: Spielzeug, Spielereien, Labor, Editoren, Extras, Kreativ (Fernsteuerung: eigene Seite, ghost18remote.php)');
foreach (G18T_SECTIONS as $s) t(g18_needs_consent($s), 'Einwilligung nötig: ' . $s);
t((G18V_KINDS['toys'][0] ?? '') === 'labor' && g18v_schema('toys')['idp'] === 'p' && g18v_schema('toys')['max'] === 100, 'Tresor-Bereich „toys“ (eigene Muster) gehört zur Einwilligung „Labor“');
$blk = function (int $len = 120) { return base64_encode('NXS2' . chr(17) . chr(8) . chr(1) . random_bytes(16) . random_bytes(12) . random_bytes(16) . random_bytes($len)); };
t(g18v_blob_problem('toys', $blk()) === '' && g18v_blob_problem('toys', base64_encode('t;loop;0,0;2,100' . str_repeat(' ', 60))) !== '', 'Muster nur als Chiffretext (Klartext-Code abgelehnt)');

// ---------- Einstellungen ----------
$uA = $as($A);
t(g18t_cfg($A) === G18T_DEF, 'Standard: 127.0.0.1:12345, 100 %, nicht automatisch');
t(throws(fn() => g18t_cfg_set($uA, ['max' => '50']), '/Ghost18|aus/'), 'ohne Opt-in: Einstellungen gesperrt');
g18_optin_set($uA, true, true);
foreach ([['host' => '192.168.0.2'], ['host' => 'evil.test'], ['host' => '127.0.0.1.nip.io'], ['port' => '80'], ['port' => '70000'], ['port' => '12a45'], ['port' => ' 1'], ['max' => '101'], ['max' => '-5'], ['max' => '5.5'], ['max' => 'x']] as $bad)
    t(throws(fn() => g18t_cfg_set($uA, $bad)) && g18t_cfg($A) === G18T_DEF, 'abgelehnt: ' . json_encode($bad));
$c = g18t_cfg_set($uA, ['host' => 'localhost', 'port' => '23456', 'conn' => '1', 'auto' => '1']);
t($c['host'] === 'localhost' && $c['port'] === 23456 && $c['auto'] === true && $c['max'] === 100, 'Brücke gespeichert (localhost:23456, automatisch)');
g18t_cfg_set($uA, ['max' => '40']);
t(g18t_cfg($A)['max'] === 40 && g18t_cfg($A)['host'] === 'localhost', 'Höchststärke geändert, Rest bleibt');
g18t_cfg_set($uA, ['conn' => '1']);
t(g18t_cfg($A)['auto'] === false, 'Formular ohne Haken → nicht mehr automatisch');
user_pref_set($A, G18T_PREF, '{"host":"10.0.0.1","port":5,"max":900}');
t(g18t_cfg($A)['host'] === '127.0.0.1' && g18t_cfg($A)['port'] === 12345 && g18t_cfg($A)['max'] === 100, 'kaputter Speicher → nur erlaubte Werte');
g18t_cfg_set($uA, ['host' => 'localhost', 'port' => '23456', 'max' => '40']);
t(g18t_cfg($B)['max'] === 100, 'Einstellungen je Konto getrennt');

// ---------- CSP ----------
$csp = g18t_csp(g18t_cfg($A));
t(str_contains($csp, "connect-src 'self' ws://localhost:23456;") && substr_count($csp, 'ws://') === 1 && !str_contains($csp, 'ws://127.0.0.1'), 'CSP der Spielzeug-Seiten: genau die gewählte Loopback-Adresse');
t(str_contains($csp, "script-src 'self';") && !str_contains($csp, 'unsafe-eval') && !preg_match("/script-src[^;]*unsafe-inline/", $csp), 'CSP bleibt ohne Inline-Skripte');
t(str_contains(g18t_csp(['host' => 'evil.test', 'port' => 1]), "ws://127.0.0.1:12345;"), 'CSP: nie fremde Hosts/Ports');
t(!str_contains(G18_CSP, 'ws:') && str_contains(G18_CSP, "connect-src 'self';"), 'Grund-CSP aller anderen Ghost18-Seiten unverändert (kein ws:)');
$g18p = (string)file_get_contents($root . '/g18.php');
t((bool)preg_match("/if \(g18t_is\(\(string\)\(\\\$_GET\['s'\] \?\? ''\)\) && !headers_sent\(\)\) header\('Content-Security-Policy: ' \. g18t_csp\(/", $g18p)
  && strpos($g18p, 'g18t_csp(') > strpos($g18p, '$why = g18_gate($me);'), 'g18.php: CSP-Erweiterung nur auf Spielzeug-Seiten und erst nach dem Tor');
$wsl = array_values(array_filter(explode("\n", (string)file_get_contents($root . '/inc/modules/ghost18toys.php') . "\n" . (string)file_get_contents($root . '/inc/modules/ghost18.php')), fn($l) => str_contains($l, 'ws://') && !preg_match('#^\s*\*#', $l)));
t(count($wsl) === 2 && str_contains($wsl[0], 'function g18t_csp') === false && str_contains($wsl[0], "connect-src 'self' ws://") && str_contains($wsl[1], '<code data-no-i18n>ws://'), 'ws:// nur in g18t_csp und der Hilfe');

// ---------- Herzschlag (Totmann) ----------
[$code, $j] = g18t_beat($uA, 'spiel');
t($code === 403 && $j['why'] === 'einwilligung', 'Herzschlag ohne Einwilligung der Funktion → 403');
g18_consent_set($uA, 'spiel', true);
[$code, $j] = g18t_beat($uA, 'spiel');
t($code === 200 && $j['ok'] && $j['max'] === 40 && $j['consent']['spiel'] === 1 && $j['consent']['toys'] === 0 && isset($j['consent']['remote']) && $j['every'] <= 2500, 'Herzschlag: ok, Höchststärke, Einwilligungen (echte Geräte brauchen „Spielzeug“)');
t(g18t_beat($uA, 'overview')[0] === 400 && g18t_beat($uA, 'remote')[1]['why'] === 'einwilligung', 'Herzschlag nur für Spielzeug-Seiten (+ Fernsteuerung E5, mit eigener Einwilligung)');
t(g18t_beat(null, 'spiel')[1]['why'] === 'login', 'nicht angemeldet → 403');
$uN = $as($N); t(g18t_beat($uN, 'spiel')[1]['why'] === 'alter', 'ohne Verified 18+ → 403');
$uA = $as($A);
set_setting('discord_nsfw_off', '1');
t(g18t_beat($uA, 'spiel') === [403, ['ok' => false, 'why' => 'panik']], 'Not-Aus → 403 panik');
$uO = $as($owner); g18_optin_set($uO, true, true); g18_consent_set($uO, 'spiel', true);
t(g18_gate($uO) === '' && g18t_beat($uO, 'spiel') === [403, ['ok' => false, 'why' => 'panik']], 'Not-Aus stoppt Spielzeug auch bei der Besitzerin (sie bleibt nur zum Aufheben drin)');
$po = g18_render_shell(['me' => $uO, 's' => 'spiel', 'owner' => true, 'panic' => true]);
t(str_contains($po, 'data-panic="1"') && str_contains($po, 'data-g18t="stop"') && !str_contains($po, 'data-g18t="connect"'), 'Besitzerin bei Not-Aus: nur ALLES STOPPEN, kein Verbinden');
set_setting('discord_nsfw_off', '');
$uA = $as($A);
g18_consent_set($uA, 'spiel', false);
t(g18t_beat($uA, 'spiel')[0] === 403, 'Widerruf → nächster Herzschlag 403');
$api = (string)file_get_contents($root . '/g18api.php');
t((bool)preg_match("/case 'toys_beat':\s*\[\\\$code, \\\$j\] = g18t_beat\(\\\$me,/", $api) && strpos($api, "case 'toys_beat'") > strpos($api, 'csrf_valid()'), 'g18api.php: Herzschlag nach Anmeldung/CSRF/Herkunft');

// ---------- Seiten ----------
$pc = g18_render_shell(['me' => $uA, 's' => 'toys']);
t(str_contains($pc, 'Einwilligung nötig') && str_contains($pc, 'data-g18t="stop"') && str_contains($pc, 'data-stoponly="1"') && !str_contains($pc, 'data-g18t="connect"')
  && str_contains($pc, 'assets/js/g18-toys-core.js') && str_contains($pc, 'assets/js/g18-toys.js') && $noInline($pc), 'ohne Einwilligung: Einwilligungs-Karte + ALLES STOPPEN (kein Verbinden)');
t(strpos($pc, 'data-g18t="stop"') < strpos($pc, 'Einwilligung nötig'), 'ALLES STOPPEN steht vor der Einwilligungs-Karte');
foreach (G18T_SECTIONS as $s) {
    g18_consent_set($uA, $s, true);
    $p = g18_render_shell(['me' => $uA, 's' => $s]);
    t(str_contains($p, 'aria-keyshortcuts="Escape"') && str_contains($p, 'data-g18t="connect"') && str_contains($p, 'id="g18Toys" data-s="' . $s . '"') && str_contains($p, '[[Platzhalter: toys_hint_' . $s)
      && str_contains($p, e(G18_TEXT_CORE['toys_stop_hint']['de'])) && $noInline($p) && !str_contains($p, 'data-stoponly'), 'Seite ' . $s . ': Steuerleiste, Daten, Grok-Platzhalter, Schutzsatz, keine Inline-Skripte');
}
$pl = g18_render_shell(['me' => $uA, 's' => 'labor']);
t(str_contains($pl, 'data-g18v-kind="toys"') && str_contains($pl, 'assets/js/g18-vault.js') && str_contains($pl, '[[Platzhalter: vault_toys'), 'Labor: Tresor-Karte für eigene Muster');
t(str_contains(g18_render_shell(['me' => $uA, 's' => 'spiel']), 'data-g18v-kind="toys"'), 'andere Spielzeug-Seiten mit Labor-Einwilligung: Tresor-Karte');
g18_consent_set($uA, 'labor', false);
$ps = g18_render_shell(['me' => $uA, 's' => 'spiel']);
t(!str_contains($ps, 'data-g18v-kind') && !str_contains($ps, 'g18-vault.js') && str_contains($ps, 'Einwilligung <a href="g18.php?s=labor">'), 'ohne Labor-Einwilligung: kein Tresor (sonst 403-Schleife), Hinweis');
t(str_contains($ps, 'data-max="40"') && str_contains($ps, 'max="40"') && str_contains($ps, 'data-host="localhost" data-port="23456"'), 'Seite übernimmt Höchststärke und Brücke');
$pt = g18_render_shell(['me' => $uA, 's' => 'toys']);
t(str_contains($pt, 'name="act" value="g18_toys_cfg"') && str_contains($pt, '<code data-no-i18n>ws://localhost:23456</code>') && str_contains($pt, 'Verbindung klappt nicht?'), 'Spielzeug: Verbindungs-Einstellungen + Hilfe');
$pov = g18_render_shell(['me' => $uA, 's' => 'overview']);
t(!str_contains($pov, 'g18-toys') && !str_contains($pov, 'data-g18t='), 'andere Seiten laden den Treiber nicht');
$pz = g18_render_shell(['me' => $uA, 's' => 'zentrale']);
t(str_contains($pz, 'id="g18tz"') && str_contains($pz, 'name="max"') && str_contains($pz, 'value="40"') && str_contains($pz, '[[Platzhalter: zentrale_toys') && $noInline($pz), 'Zentrale: Spielzeug-Grenze (Höchststärke)');
g18_consent_set($uA, 'lust', true);
t(str_contains(g18_render_shell(['me' => $uA, 's' => 'lust']), 'In Arbeit') && !str_contains(g18_render_shell(['me' => $uA, 's' => 'lust']), 'g18-toys'), 'Lust & PCS bleibt „In Arbeit“ (nicht Teil von E4)');
$uN = $as($N); $pn = g18_render_shell(['me' => $uN, 's' => 'toys']);
t(!str_contains($pn, 'g18-toys') && !str_contains($pn, 'data-g18t'), 'ohne Tor: nichts vom Spielzeug');
$uA = $as($A);

// ---------- Texte (Grok) ----------
t(isset(G18_TEXT_GROUPS['spielzeug']) && count(g18_text_group_keys('spielzeug')) === 9 && str_contains(g18_text_prompt('spielzeug'), 'toys_hint_kreativ'), 'Grok-Gruppe „Spielzeug“ mit festen Schlüsseln');
t(isset(G18_TEXT_CORE['toys_stop_hint']['de'], G18_TEXT_CORE['toys_stop_hint']['en']), 'fester Schutzsatz zur Steuerleiste (vom Code angehängt)');

// ---------- Export / Löschen ----------
require_once $root . '/inc/modules/adult94.php';
$col = a94_collect($A, $vaA);
t(isset($col['data']['g18_toys']) && str_contains(json_encode($col['data']['g18_toys']), '23456'), 'daten18.php-Export enthält die Spielzeug-Einstellungen');
$me = (string)file_get_contents($root . '/inc/modules/me.php');
t(str_contains($me, "!str_starts_with((string)\$k, 'g18_')"), 'allgemeiner Datenexport (Mein Bereich) ohne g18_*-Schlüssel');
$del = a94_delete($A, $vaA, 'test');
t(($del['g18_toys'] ?? 0) === 1 && user_pref($A, G18T_PREF) === '' && g18t_cfg($A) === G18T_DEF, 'daten18.php „alle 18+-Daten löschen“: Spielzeug-Einstellungen weg');
user_pref_set($B, G18T_PREF, '{"max":10}'); g18_delete_user($B);
t(user_pref($B, G18T_PREF) === '', 'Konto löschen entfernt die Spielzeug-Einstellungen');

// ---------- Quellen / Wörterbuch ----------
$js = (string)file_get_contents($root . '/assets/js/g18-toys.js') . (string)file_get_contents($root . '/assets/js/g18-toys-core.js');
t(!str_contains($js, G18_DISPLAY) && !preg_match('/localStorage|sessionStorage|indexedDB/', $js) && !str_contains($js, 'innerHTML') && !preg_match('/navigator\.bluetooth/', $js), 'Treiber/Ansicht: kein Anzeigename, kein Browser-Speicher, kein innerHTML, kein Web Bluetooth');
t(!preg_match('#ws://(?!\'|"|127\.0\.0\.1|localhost)#', $js) && str_contains($js, "var HOSTS = ['127.0.0.1', 'localhost'];"), 'Treiber: nur Loopback');
$gd = g18_dict();
$pubDict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(isset($gd['en']['ALLES STOPPEN'], $gd['fr']['Muster-Mixer'], $gd['ja']['Funscript abspielen'], $gd['en']['Test-Modus (ohne Gerät)']), 'neue Spielzeug-Texte im Ghost18-Wörterbuch (hinter dem Tor)');
$found = array_values(array_filter(['ALLES STOPPEN', 'Funscript', 'Muster-Mixer', 'Edging', 'Intiface', 'Spielzeug-Grenze'], fn($w) => stripos($pubDict, $w) !== false));
t($found === [], 'site-dict.js (öffentlich) ohne Spielzeug-Begriffe' . ($found ? ': ' . implode(', ', $found) : ''));

// ---------- Browser-Treiber (Node) ----------
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') echo "--   Node fehlt – tools/tests/g18_toys_test.js übersprungen\n";
else {
    exec(escapeshellarg($node) . ' ' . escapeshellarg($root . '/tools/tests/g18_toys_test.js') . ' 2>&1', $out, $rc);
    t($rc === 0, 'Browser-Treiber (Node, Attrappe Intiface): Handshake, Befehle, Höchststärke, Totmann, Stopp, Panik, Einwilligung' . ($rc ? "\n" . implode("\n", array_slice($out, -8)) : ''));
}

@array_map('unlink', glob($tmp . '/sess_*') ?: []);
echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN" : "Alle $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
