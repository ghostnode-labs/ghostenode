<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostSocials ↔ Webseite, Server-zu-Server-Schnittstelle (inc/modules/sozapi.php, sozapi.php, inc/admin/sozapi_card.php, OIDC-App „ghostsozials“).
 * Signatur gut/schlecht, Wiederholung, Zeitfenster, Antwort an Einmal-Nummer gebunden, Schlüsselwechsel (kid), fail closed, Bann, Not-Aus, 18+-Sperre
 * Stufe 1, Tor für Unverifizierte, perm.check, audit.write mit Begrenzung, keine Datenlecks, Testvektoren (tools/tests/fixtures/sozapi/vectors.json),
 * Senden + Warteschlange + Abgleich, OIDC-Härtung (PKCE/state/nonce/redirect). Nur Attrappen: kein echtes GhostSocials, kein Netz.
 *   php tools/tests/sozapi_test.php < /dev/null                    (SQLite)
 *   php tools/ci/my.php tools/tests/sozapi_test.php < /dev/null    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsozapi-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
const SECRET_A = 'AAAAAAAAAA-test-secret-A-0123456789abcdefghijklmnop';
const SECRET_B = 'BBBBBBBBBB-test-secret-B-0123456789abcdefghijklmnop';
putenv('GN_SOZAPI_ENV=' . $tmp . '/none.env');
putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_SECRET=' . SECRET_A); putenv('GN_SOZAPI_URL=http://127.0.0.1:18999');
putenv('GN_SOZAPI_KID_PREV'); putenv('GN_SOZAPI_SECRET_PREV');
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/sozapi.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
require_once __DIR__ . '/../../inc/core/webauthn.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/modules/botsso.php';
require_once __DIR__ . '/../../inc/modules/oauth.php';
require_once __DIR__ . '/../../inc/modules/oidc.php';
require_once __DIR__ . '/../../inc/modules/bans.php';
require_once __DIR__ . '/../../inc/modules/hebel18.php';
require_once __DIR__ . '/../../inc/modules/age18acc.php';
require_once __DIR__ . '/../../inc/modules/mstdn.php';
require_once __DIR__ . '/../../inc/modules/sozapi.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/mastodon_card.php';
require_once __DIR__ . '/_2fa.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$db->prepare('DELETE FROM settings WHERE key = ?')->execute([HB18_KEY]);
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
sozapi_cfg(true);

// ---------- Hilfen: Anfrage wie GhostSocials, Antwort prüfen wie GhostSocials ----------
$keyTo = fn(string $secret) => sozapi_key($secret, SOZAPI_CTX_TO_SITE);   // signiert GhostSocials
$keyFrom = fn(string $secret) => sozapi_key($secret, SOZAPI_CTX_TO_SOZ);  // signiert die Webseite
$NOW = time();
$call = function (string $act, array $d = [], array $o = []) use ($keyTo, &$NOW) {
    $now = $o['now'] ?? $NOW; $secret = $o['secret'] ?? SECRET_A; $kid = $o['kid'] ?? 'k1';
    $body = ($o['body'] ?? ['t' => 'q', 'act' => $act, 'ts' => $o['ts'] ?? $now, 'n' => $o['n'] ?? bin2hex(random_bytes(16))]) + $d;
    $raw = $o['raw'] ?? sozapi_json($body);
    $sig = $o['sig'] ?? sozapi_sign($raw, $o['key'] ?? $keyTo($secret));
    $r = sozapi_handle($o['method'] ?? 'POST', $raw, $sig, $kid, $now, $o['ip'] ?? '203.0.113.50');
    return ['code' => $r[0], 'raw' => $r[1], 'kid' => $r[2], 'sig' => $r[3], 'j' => json_decode($r[1], true) ?: [], 'req' => $body, 'req_raw' => $raw];
};
/** Antwort genau so prüfen wie GhostSocials es muss: Signatur (Richtung Webseite → GhostSocials), t=r, n/act der Anfrage, ts im Fenster */
$bound = function (array $r, string $secret = SECRET_A, string $kid = 'k1') use ($keyFrom, &$NOW) {
    if ($r['sig'] === '' || $r['kid'] !== $kid || !sozapi_sig_ok($r['raw'], $r['sig'], $keyFrom($secret))) return false;
    $j = $r['j'];
    return ($j['t'] ?? '') === 'r' && ($j['n'] ?? '') === $r['req']['n'] && ($j['act'] ?? '') === $r['req']['act'] && abs($NOW - (int)($j['ts'] ?? 0)) <= SOZAPI_WINDOW;
};

// ---------- Testvektoren (gemeinsam mit der Rails-Seite R1b) ----------
$V = json_decode((string)file_get_contents(__DIR__ . '/fixtures/sozapi/vectors.json'), true);
t(is_array($V) && count($V['cases'] ?? []) >= 20 && ($V['version'] ?? 0) === SOZAPI_VERSION, 'Testvektoren: Datei lesbar, Version passt');
// HKDF unabhängig von hash_hkdf nach RFC 5869 von Hand: PRK = HMAC(Salz = 32 Nullbytes, IKM); T1 = HMAC(PRK, info || 0x01)
$hk = function (string $ikm, string $info) { $prk = hash_hmac('sha256', $ikm, str_repeat("\0", 32), true); return hash_hmac('sha256', $info . "\x01", $prk, true); };
t(bin2hex($hk($V['secret'], SOZAPI_CTX_TO_SITE)) === $V['hkdf']['key_ghostsozials_to_site_hex'] && bin2hex($hk($V['secret'], SOZAPI_CTX_TO_SOZ)) === $V['hkdf']['key_site_to_ghostsozials_hex']
    && bin2hex($hk($V['secret_prev'], SOZAPI_CTX_TO_SITE)) === $V['hkdf']['key_prev_ghostsozials_to_site_hex'], 'Vektoren: HKDF von Hand (RFC 5869) = Schlüssel der Datei; beide Richtungen verschieden');
t($V['hkdf']['key_ghostsozials_to_site_hex'] !== $V['hkdf']['key_site_to_ghostsozials_hex'], 'Vektoren: die zwei Richtungsschlüssel sind verschieden');
putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_SECRET=' . $V['secret']); putenv('GN_SOZAPI_KID_PREV=k0'); putenv('GN_SOZAPI_SECRET_PREV=' . $V['secret_prev']); sozapi_cfg(true);
$vbad = [];
foreach ($V['cases'] as $c) {
    $ok = true;
    if ($c['kind'] === 'request') {
        if ($c['expect'] === 'site_request') {   // Anfrage der Webseite: Signatur mit dem Webseiten-Richtungsschlüssel
            $ok = sozapi_sig_ok($c['raw'], $c['sig'], sozapi_key($V['secret'], SOZAPI_CTX_TO_SOZ)) && !sozapi_sig_ok($c['raw'], $c['sig'], sozapi_key($V['secret'], SOZAPI_CTX_TO_SITE));
        } else {
            if (isset($c['replay_of'])) { $r = sozapi_handle('POST', $c['raw'], $c['sig'], $c['kid'], $c['now'], '198.51.100.9'); $ok = $r[0] === 403 && (json_decode($r[1], true)['error'] ?? '') === 'replay'; }
            else {
                $r = sozapi_handle('POST', $c['raw'], $c['sig'], $c['kid'], $c['now'], '198.51.100.' . random_int(10, 250));
                $j = json_decode($r[1], true) ?: [];
                $map = ['ok' => [200, null], 'ok_prev' => [200, null], 'bad_auth' => [401, 'bad_auth'], 'stale' => [403, 'stale'], 'bad_request' => [400, 'bad_request']];
                [$hc, $er] = $map[$c['expect']];
                $ok = $r[0] === $hc && ($er === null ? !isset($j['error']) && isset($j['ok']) : ($j['error'] ?? '') === $er);   // „ok“-Fälle: keine Fehlerantwort (Tor-/Rechte-Ergebnisse dürfen ok=false sein)
                if ($ok && $c['expect'] === 'bad_auth') $ok = $r[3] === '';   // ohne gültige Signatur nie eine signierte Antwort
                if ($ok && in_array($c['expect'], ['ok', 'ok_prev'], true)) {   // Antwort gebunden + mit dem Webseiten-Schlüssel des verwendeten kid signiert
                    $sec = $c['expect'] === 'ok' ? $V['secret'] : $V['secret_prev'];
                    $ok = $r[2] === $c['kid'] && sozapi_sig_ok($r[1], $r[3], sozapi_key($sec, SOZAPI_CTX_TO_SOZ)) && ($j['n'] ?? '') === json_decode($c['raw'], true)['n'] && ($j['act'] ?? '') === json_decode($c['raw'], true)['act'];
                }
            }
        }
    } else {   // Antwort-Fälle
        if ($c['expect'] === 'site_response') $ok = sozapi_sig_ok($c['raw'], $c['sig'], sozapi_key($V['secret'], SOZAPI_CTX_TO_SOZ)) && !sozapi_sig_ok($c['raw'], $c['sig'], sozapi_key($V['secret'], SOZAPI_CTX_TO_SITE));
        else {
            $ex = null;
            try { sozapi_verify_response($c['raw'], $c['sig'], $c['kid'], $c['kid'] === 'k0' ? 'k1' : $c['kid'], $V['secret'], $c['request_n'], $c['request_act'], $c['http'], $c['now']); }
            catch (SozapiClientError $e) { $ex = $e; }
            $ok = $c['expect'] === 'ok' ? $ex === null : $ex !== null;
        }
    }
    if (!$ok) $vbad[] = $c['name'];
}
t(!$vbad, 'Testvektoren: alle ' . count($V['cases']) . ' Fälle laufen wie erwartet' . ($vbad ? ' – FEHLER: ' . implode(' | ', $vbad) : ''));
putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_SECRET=' . SECRET_A); putenv('GN_SOZAPI_KID_PREV'); putenv('GN_SOZAPI_SECRET_PREV'); sozapi_cfg(true);

// ---------- Konfiguration ----------
$c = sozapi_cfg();
t($c['kid'] === 'k1' && $c['url'] === 'http://127.0.0.1:18999' && $c['prev'] === '' && isset($c['keys']['k1']) && sozapi_enabled(), 'Konfiguration aus der Umgebung: Kennung, Ziel, Schlüssel');
t(sozapi_url_clean('https://social.example.org') === 'https://social.example.org' && sozapi_url_clean('https://social.example.org/') === 'https://social.example.org' && sozapi_url_clean('http://127.0.0.1:3000') === 'http://127.0.0.1:3000'
    && sozapi_url_clean('http://[::1]:3000') === 'http://[::1]:3000', 'Ziel: https-Host, Loopback erlaubt');
t(sozapi_url_clean('http://social.example.org') === '' && sozapi_url_clean('https://social.example.org/siteapi') === '' && sozapi_url_clean('https://u:p@social.example.org') === '' && sozapi_url_clean('https://127.0.0.1') === ''
    && sozapi_url_clean('http://10.0.0.5:3000') === '' && sozapi_url_clean('https://social.example.org?x=1') === '' && sozapi_url_clean('ftp://x.example') === '', 'Ziel: kein http außer Loopback, kein Pfad/Login/Abfrage, keine IP, kein fremdes Schema');
putenv('GN_SOZAPI_SECRET=zu-kurz'); $x = sozapi_cfg(true); t($x['kid'] === '' && !sozapi_enabled() && !sozapi_configured(), 'zu kurzes Geheimnis → nicht eingerichtet (fail closed)');
putenv('GN_SOZAPI_SECRET=' . str_repeat('CHANGE_ME_', 6)); $x = sozapi_cfg(true); t($x['kid'] === '', 'Platzhalter-Geheimnis (wenig verschiedene Zeichen) → nicht eingerichtet');
putenv('GN_SOZAPI_SECRET=' . SECRET_A); putenv('GN_SOZAPI_KID=k 1!'); $x = sozapi_cfg(true); t($x['kid'] === '' , 'ungültige Kennung → nicht eingerichtet'); putenv('GN_SOZAPI_KID=k1');
putenv('GN_SOZAPI_URL=http://evil.example'); $x = sozapi_cfg(true); t($x['kid'] === 'k1' && $x['url'] === '' && !sozapi_enabled() && sozapi_configured(), 'Ziel ungültig → Empfang geht, Senden aus'); putenv('GN_SOZAPI_URL=http://127.0.0.1:18999');
// env-Datei (nur wenn kein Geheimnis in der Umgebung), nur Zeilen NAME='wert'
putenv('GN_SOZAPI_SECRET'); putenv('GN_SOZAPI_URL'); putenv('GN_SOZAPI_KID');
file_put_contents($tmp . '/web.env', "GN_SOZAPI_KID='kf'\nGN_SOZAPI_SECRET='" . SECRET_B . "'\nGN_SOZAPI_URL='https://social.example.org'\nEVIL='x'\n; GN_SOZAPI_KID_PREV='no'\n"); putenv('GN_SOZAPI_ENV=' . $tmp . '/web.env');
$x = sozapi_cfg(true); t($x['kid'] === 'kf' && $x['url'] === 'https://social.example.org' && ($x['keys']['kf'] ?? '') === SECRET_B && $x['prev'] === '', 'env-Datei wird gelesen (NAME=\'wert\'), fremde Zeilen ignoriert');
putenv('GN_SOZAPI_ENV=' . $tmp . '/none.env'); putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_SECRET=' . SECRET_A); putenv('GN_SOZAPI_URL=http://127.0.0.1:18999'); sozapi_cfg(true);
// nicht eingerichtet → 503, nichts wird verarbeitet
putenv('GN_SOZAPI_SECRET'); sozapi_cfg(true);
$r = $call('state.get'); t($r['code'] === 503 && ($r['j']['error'] ?? '') === 'not_configured' && $r['sig'] === '', 'ohne Schlüssel: 503 not_configured, unsigniert');
putenv('GN_SOZAPI_SECRET=' . SECRET_A); sozapi_cfg(true);

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $TOTP = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('szown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$mkrole = function (array $perms, string $name = '') use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name !== '' ? $name . bin2hex(random_bytes(2)) : 'SZ' . bin2hex(random_bytes(4))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$R_USER = $mkrole(['social.access']); $R_MOD = $mkrole(['social.access', 'social.moderate', 'federation.moderate']); $R_NOACC = $mkrole(['media.browse']);
$R_ADM = $mkrole(['social.access', 'system.manage']); $R_FED = $mkrole(['social.access', 'federation.moderate']);
$verify = function (int $uid) use ($db) { acc18_apply($uid, 30, 'Persönlich bekannt, Alter sicher (Test)', 'Besitzerin (Test)'); $db->prepare('UPDATE age_manual_acc SET nsfw_on = 1 WHERE user_id = ?')->execute([$uid]); };
$A = auth_create('sza' . $sfx, $PW, $R_USER, 'Anna Ä');          // normales Mitglied, ohne 2FA, nicht verifiziert
$B = auth_create('szb' . $sfx, $PW, $R_USER, 'Bruno');            // Mitglied, verifiziert 18+
$MOD = auth_create('szm' . $sfx, $PW, $R_MOD, 'Moderator');      // Moderator mit 2FA
$MOD0 = auth_create('szn' . $sfx, $PW, $R_MOD, 'Moderator ohne 2FA');
$NA = auth_create('szx' . $sfx, $PW, $R_NOACC, 'Ohne Recht');
$ADM = auth_create('szd' . $sfx, $PW, $R_ADM, 'Admin');         // system.manage + 2FA
$BAN = auth_create('szq' . $sfx, $PW, $R_USER, 'Gebannt');
$INA = auth_create('szi' . $sfx, $PW, $R_USER, 'Inaktiv');
$EXP = auth_create('sze' . $sfx, $PW, $R_USER, 'Abgelaufen');
$TV = auth_create('szt' . $sfx, $PW, $R_FED, 'Team verifiziert');   // Team (federation.moderate endet auf .moderate), verifiziert, 2FA
$MIN = auth_create('szj' . $sfx, $PW, $R_USER, 'Unter 18');
foreach ([$MOD, $ADM, $TV, $A, $B] as $id) totp_enable($id, $TOTP);
foreach ([$B, $TV] as $id) $verify($id);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$INA]);
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $EXP]);
mstdn_schema(); $db->prepare("INSERT INTO mstdn_age (user_id, status, ts) VALUES (?, 'minor', ?)")->execute([$MIN, time()]);
$banId = ban_create(user_load($O), ['who' => '#' . $BAN, 'reason' => 'Test Grund (sozapi)']);
$UG = fn(int $id, array $o = []) => $call('user.get', ['sub' => (string)$id], $o);
$GATE = fn(int $id, string $area, array $o = []) => $call('gate.check', ['sub' => (string)$id, 'area' => $area], $o)['j'];

// ---------- Signatur, Wiederholung, Zeitfenster, Bindung ----------
$r = $call('state.get');
t($r['code'] === 200 && ($r['j']['ok'] ?? false) === true && $r['kid'] === 'k1', 'gültige Anfrage: 200, ok, kid in der Antwort (' . $engine . ')');
t($bound($r), 'Antwort ist signiert (Richtung Webseite → GhostSocials) und an n/act/ts der Anfrage gebunden');
t(!sozapi_sig_ok($r['raw'], $r['sig'], $keyTo(SECRET_A)), 'Antwort ist NICHT mit dem Richtungsschlüssel der Gegenseite signiert (Richtungen nicht vertauschbar)');
$r2 = $call('state.get'); t($r['req']['n'] !== $r2['req']['n'] && ($r2['j']['n'] ?? '') !== ($r['j']['n'] ?? ''), 'jede Antwort trägt die Einmal-Nummer ihrer eigenen Anfrage');
$bad = $call('state.get', [], ['sig' => str_repeat('A', 43)]);
t($bad['code'] === 401 && ($bad['j']['error'] ?? '') === 'bad_auth' && $bad['sig'] === '' && $bad['kid'] === '', 'falsche Signatur: 401, unsigniert, ohne Einzelheiten');
$nBefore = (int)$one('SELECT COUNT(*) FROM sozapi_nonce'); $x = $call('state.get', [], ['sig' => str_repeat('C', 43)]); t((int)$one('SELECT COUNT(*) FROM sozapi_nonce') === $nBefore, 'unsignierte/falsche Anfragen belegen keine Einmal-Nummer (kein Füllen der Tabelle)');
$body = $call('state.get'); $raw = $body['req_raw'];
$bad = sozapi_handle('POST', $raw . ' ', sozapi_sign($raw, $keyTo(SECRET_A)), 'k1', $NOW, '203.0.113.50'); t($bad[0] === 401, 'Körper nach dem Signieren verändert → 401');
$bad = $call('state.get', [], ['key' => $keyFrom(SECRET_A)]); t($bad['code'] === 401, 'Anfrage mit dem Schlüssel der falschen Richtung → 401');
$bad = $call('state.get', [], ['key' => hash_hmac('sha256', 'x', 'y', true)]); t($bad['code'] === 401, 'Anfrage mit fremdem Schlüssel → 401');
$bad = $call('state.get', [], ['kid' => 'k9']); t($bad['code'] === 401 && $bad['sig'] === '', 'unbekannte Schlüssel-Kennung → 401');
$bad = $call('state.get', [], ['sig' => '']); t($bad['code'] === 401, 'fehlende Signatur → 401');
$bad = $call('state.get', [], ['sig' => substr(sozapi_sign($raw, $keyTo(SECRET_A)), 0, 42)]); t($bad['code'] === 401, 'zu kurze Signatur → 401');
$bad = $call('state.get', [], ['method' => 'GET']); t($bad['code'] === 405, 'GET → 405');
// Wiederholung
$once = $call('user.get', ['sub' => (string)$A]);
$rep = sozapi_handle('POST', $once['req_raw'], sozapi_sign($once['req_raw'], $keyTo(SECRET_A)), 'k1', $NOW, '203.0.113.50');
$rj = json_decode($rep[1], true);
t($once['code'] === 200 && $rep[0] === 403 && ($rj['error'] ?? '') === 'replay' && ($rj['n'] ?? '') === $once['req']['n'] && $rep[3] !== '', 'dieselbe Anfrage ein zweites Mal → 403 replay (signiert, an n gebunden)');
t((int)$one('SELECT COUNT(*) FROM sozapi_nonce WHERE n = ?', [$once['req']['n']]) === 1, 'Einmal-Nummer steht genau einmal in der Tabelle (eindeutiger Schlüssel)');
$o = $call('state.get', [], ['ts' => $NOW - 121]); t($o['code'] === 403 && ($o['j']['error'] ?? '') === 'stale' && $bound($o), 'Zeitstempel 121 s alt → 403 stale (signiert)');
$o = $call('state.get', [], ['ts' => $NOW + 121]); t($o['code'] === 403 && ($o['j']['error'] ?? '') === 'stale', 'Zeitstempel 121 s in der Zukunft → 403 stale');
$o = $call('state.get', [], ['ts' => $NOW - 119]); t($o['code'] === 200, 'Zeitstempel 119 s alt → ok (Fenster ± 120 s)');
$o = $call('state.get', [], ['ts' => (string)$NOW]); t($o['code'] === 403, 'ts als Text statt Zahl → abgelehnt');
$stale = $call('state.get', [], ['ts' => $NOW - 500, 'n' => $once['req']['n']]); t($stale['code'] === 403 && ($stale['j']['error'] ?? '') === 'stale', 'alter Zeitstempel wird vor der Einmal-Nummer geprüft');
// Form
$o = $call('state.get', [], ['body' => ['t' => 'q', 'act' => 'state.get', 'ts' => $NOW, 'n' => 'XYZ']]); t($o['code'] === 400 && $o['sig'] === '', 'ungültige Einmal-Nummer → 400 unsigniert');
$o = $call('state.get', [], ['body' => ['t' => 'q', 'act' => 'state.get', 'ts' => $NOW]]); t($o['code'] === 400, 'ohne Einmal-Nummer → 400');
$o = $call('state.get', [], ['body' => ['t' => 'r', 'act' => 'state.get', 'ts' => $NOW, 'n' => bin2hex(random_bytes(16))]]); t($o['code'] === 400, 'Typ „r“ als Anfrage → 400 (Anfrage/Antwort nicht verwechselbar)');
$o = $call('wer.bist.du'); t($o['code'] === 400 && ($o['j']['error'] ?? '') === 'unknown_act' && $bound($o), 'unbekannte Aktion → 400 unknown_act (signiert)');
$o = $call('state.get', [], ['raw' => '[1,2]', 'sig' => sozapi_sign('[1,2]', $keyTo(SECRET_A))]); t($o['code'] === 400, 'JSON ohne Objekt → 400');
$o = $call('state.get', [], ['raw' => 'kein json', 'sig' => sozapi_sign('kein json', $keyTo(SECRET_A))]); t($o['code'] === 400, 'kein JSON (aber richtig signiert) → 400');
$big = str_repeat('x', SOZAPI_MAX_BODY + 1); $o = sozapi_handle('POST', $big, sozapi_sign($big, $keyTo(SECRET_A)), 'k1', $NOW, '203.0.113.50'); t($o[0] === 413, 'Körper > 64 KB → 413');
$o = sozapi_handle('POST', '', '', 'k1', $NOW, '203.0.113.50'); t($o[0] === 400, 'leerer Körper → 400');
// Brute-Force-Bremse je IP
$ipx = '198.51.100.200'; $codes = [];
for ($i = 0; $i < 33; $i++) $codes[] = $call('state.get', [], ['sig' => str_repeat('B', 43), 'ip' => $ipx])['code'];
t($codes[0] === 401 && end($codes) === 429, 'viele falsche Signaturen von einer IP → 429');
t($call('state.get', [], ['ip' => $ipx, 'sig' => str_repeat('D', 43)])['code'] === 429 && $call('state.get', [], ['ip' => '198.51.100.201', 'sig' => str_repeat('D', 43)])['code'] === 401, 'Bremse gilt je IP (andere IP unberührt)');
t($call('state.get', [], ['ip' => $ipx])['code'] === 200, 'Bremse sperrt nie eine gültig signierte Anfrage derselben IP aus (kein Aussperren von GhostSocials über gemeinsame IP)');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostSocials-API: Anfrage abgelehnt'") >= 1 && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'GhostSocials-API: Anfrage abgelehnt'") <= 12, 'abgelehnte Anfragen: ins Protokoll, aber gedrosselt (kein Fluten)');

sozapi_rate_hit('tst:600', 600, 5, $NOW); sozapi_rate_hit('tst:60', 60, 5, $NOW);
t((int)$one('SELECT win FROM sozapi_rate WHERE k = ?', ['tst:600']) === intdiv($NOW, 600) * 600 && (int)$one('SELECT win FROM sozapi_rate WHERE k = ?', ['tst:60']) === intdiv($NOW, 60) * 60, 'Begrenzung: Fensterbeginn als Unix-Zeit (Fenster verschiedener Länge beim Aufräumen vergleichbar)');

// ---------- Schlüsselwechsel (kid) ----------
putenv('GN_SOZAPI_KID=k2'); putenv('GN_SOZAPI_SECRET=' . SECRET_B); putenv('GN_SOZAPI_KID_PREV=k1'); putenv('GN_SOZAPI_SECRET_PREV=' . SECRET_A); $x = sozapi_cfg(true);
t($x['kid'] === 'k2' && $x['prev'] === 'k1' && count($x['keys']) === 2, 'Wechsel: zwei Schlüssel gleichzeitig gültig');
$o = $call('state.get', [], ['kid' => 'k2', 'secret' => SECRET_B]); t($o['code'] === 200 && $bound($o, SECRET_B, 'k2'), 'Wechsel: neuer Schlüssel k2 gültig, Antwort mit k2 signiert');
$o = $call('state.get', [], ['kid' => 'k1', 'secret' => SECRET_A]); t($o['code'] === 200 && $bound($o, SECRET_A, 'k1'), 'Wechsel: alter Schlüssel k1 noch gültig, Antwort mit k1 signiert');
$o = $call('state.get', [], ['kid' => 'k1', 'secret' => SECRET_B]); t($o['code'] === 401, 'Wechsel: Geheimnis B unter Kennung k1 → 401 (Kennung wählt den Schlüssel)');
$o = $call('state.get', [], ['kid' => 'k2', 'secret' => SECRET_A]); t($o['code'] === 401, 'Wechsel: Geheimnis A unter Kennung k2 → 401');
putenv('GN_SOZAPI_KID_PREV'); putenv('GN_SOZAPI_SECRET_PREV'); sozapi_cfg(true);
$o = $call('state.get', [], ['kid' => 'k1', 'secret' => SECRET_A]); t($o['code'] === 401, 'nach dem Wechsel: alter Schlüssel nicht mehr gültig');
$o = $call('state.get', [], ['kid' => 'k2', 'secret' => SECRET_B]); t($o['code'] === 200, 'nach dem Wechsel: neuer Schlüssel gültig');
putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_SECRET=' . SECRET_A); putenv('GN_SOZAPI_KID_PREV=k1'); putenv('GN_SOZAPI_SECRET_PREV=' . SECRET_B); $x = sozapi_cfg(true); t($x['prev'] === '' && count($x['keys']) === 1, 'alte Kennung gleich der neuen → nur ein Schlüssel');
putenv('GN_SOZAPI_KID_PREV'); putenv('GN_SOZAPI_SECRET_PREV'); sozapi_cfg(true);

// ---------- user.get ----------
$u = $UG($A);
$expectKeys = ['t', 'n', 'ts', 'act', 'ok', 'found', 'deleted', 'active', 'banned', 'username', 'display', 'locale', 'roles', 'perms', 'level', 'twofa_ok', 'root', 'ids'];
t($u['code'] === 200 && array_keys($u['j']) === $expectKeys, 'user.get: genau die vorgesehenen Felder (Datensparsamkeit)');
t(($u['j']['found'] ?? false) && ($u['j']['active'] ?? false) && !$u['j']['banned'] && $u['j']['username'] === 'sza' . $sfx && $u['j']['display'] === 'Anna Ä' && $u['j']['locale'] === 'de' && $u['j']['perms'] === ['social.access'] && $u['j']['twofa_ok'] === true, 'user.get: Name, Anzeige, Sprache, Rechte, twofa_ok');
$all = json_encode($u['j']);
t(!preg_match('/password|hash|totp|secret|email|discord|session|token|ip"/i', $all), 'user.get: keine Geheimnisse/Kontaktdaten/Sitzungsdaten in der Antwort');
$dbU = user_load($A); $db->prepare('UPDATE users SET email = ?, discord_id = ?, note = ? WHERE id = ?')->execute(['geheim@example.org', '123456789012345678', 'interne Notiz', $A]);
$all = json_encode($UG($A)['j']); t(!str_contains($all, 'geheim@') && !str_contains($all, '123456789012345678') && !str_contains($all, 'interne Notiz'), 'user.get: E-Mail, Discord-ID und Notiz tauchen nie auf');
$db->prepare("UPDATE users SET totp_secret = '' WHERE id = ?")->execute([$A]); $db->prepare('DELETE FROM webauthn_credentials WHERE user_id = ?')->execute([$A]);
$u0 = $UG($A)['j']; t($u0['twofa_ok'] === false && $u0['perms'] === ['social.access'], 'ohne 2FA: twofa_ok false, social.access bleibt');
t($UG($MOD)['j']['perms'] === ['social.access', 'social.moderate', 'federation.moderate'] && $UG($MOD)['j']['level'] === 'moderator', 'Moderator mit 2FA: Moderations-Rechte + Stufe moderator');
$m0 = $UG($MOD0)['j']; t($m0['twofa_ok'] === false && $m0['perms'] === ['social.access'] && $m0['level'] === '', 'Moderator OHNE 2FA: Moderations-Rechte werden nicht ausgegeben, keine Stufe');
t($UG($ADM)['j']['level'] === 'admin' || $UG($ADM)['j']['level'] === '', 'Konto mit system.manage: Stufe nur über Systemrolle');
$b = $UG($BAN)['j']; t(($b['found'] ?? false) && $b['banned'] === true && $b['active'] === false && $b['perms'] === [] && $b['level'] === '', 'gebanntes Konto: banned, nicht aktiv, keine Rechte');
$b = $UG($INA)['j']; t($b['active'] === false && $b['perms'] === [], 'deaktiviertes Konto: nicht aktiv, keine Rechte');
$b = $UG($EXP)['j']; t($b['active'] === false && $b['perms'] === [], 'abgelaufenes Konto: nicht aktiv, keine Rechte');
$nj = $UG($NA)['j'];
t(array_keys($nj) === ['t', 'n', 'ts', 'act', 'ok', 'found', 'deleted', 'active', 'banned', 'perms'] && $nj['found'] === true && $nj['perms'] === [], 'user.get: Konto ohne Bezug zu GhostSocials → nur „vorhanden, kein Zugang“ (kein Name, keine Rollen, kein 2FA-Stand)');
$RU = auth_create('szr' . $sfx, $PW, $R_USER, 'RootAdmin'); totp_enable($RU, $TOTP); file_put_contents(SV_SUPERUSERS_FILE, 'szr' . $sfx . "\n");
t($UG($RU)['j']['level'] === 'admin' && $GATE($RU, 'admin')['ok'] === true, 'RootAdmin (Server-Liste) mit 2FA: Stufe admin, Tor admin offen (HAUPTREGEL)');
$db->prepare("UPDATE users SET totp_secret = '' WHERE id = ?")->execute([$RU]); t($UG($RU)['j']['level'] === '' && $GATE($RU, 'admin')['reason'] === 'twofa', 'RootAdmin ohne 2FA: keine Stufe, Tor admin zu');
file_put_contents(SV_SUPERUSERS_FILE, '');
$b = $UG(987654321)['j']; t($b['found'] === false && $b['deleted'] === true && $b['active'] === false && !isset($b['username']) && !isset($b['perms']), 'gelöschtes/unbekanntes Konto: found false, deleted true, sonst nichts');
$b = $call('user.get', ['sub' => '0'])['j']; t(($b['error'] ?? '') === 'bad_sub', 'sub 0 → bad_sub');
foreach (['abc', '1; DROP', '-5', '01', '12345678901', 5] as $bs) { $b = $call('user.get', ['sub' => $bs])['j']; if (($b['error'] ?? '') !== 'bad_sub') { t(false, 'sub „' . $bs . '“ muss bad_sub sein'); break; } }
t(true, 'ungültige sub-Werte (Text, Minus, führende 0, zu lang, Zahl statt Text) → bad_sub');
$b = $call('user.get', [])['j']; t(($b['error'] ?? '') === 'bad_sub', 'ohne sub → bad_sub');
// 18+-Rolle/-Status nie in user.get
$rolesB = $UG($B)['j']['roles'];
t(!in_array('Verified 18+', $rolesB, true) && !preg_grep('/18|adult|verified|nsfw/i', array_keys($UG($B)['j'])) && array_keys($UG($B)['j']) === $expectKeys, 'user.get: kein Hinweis auf Verified 18+ (Rolle, Status) – auch für verifizierte Konten nicht');
$vr = role_by_slug('verified18'); if ($vr) { $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$B, (int)$vr['id']]); $rb = $UG($B)['j']['roles']; t(!in_array((string)$vr['name'], $rb, true), 'verwaltete Rolle „Verified 18+“ erscheint nie in roles[]'); }

// ---------- gate.check ----------
$g = $GATE($A, 'access'); t($g['ok'] === true && $g['reason'] === '' && $g['ttl'] === SOZAPI_GATE_TTL && ($g['t'] ?? '') === 'r', 'gate access: Mitglied ok, ttl 15 s');
$g = $GATE($NA, 'access'); t($g['ok'] === false && $g['reason'] === 'no_access', 'gate access: ohne social.access → no_access');
$g = $GATE($BAN, 'access'); t($g['ok'] === false && $g['reason'] === 'banned', 'gate access: gebanntes Konto → banned');
$g = $GATE($INA, 'access'); t($g['ok'] === false && $g['reason'] === 'inactive', 'gate access: deaktiviert → inactive');
$g = $GATE($EXP, 'access'); t($g['ok'] === false && $g['reason'] === 'inactive', 'gate access: abgelaufen → inactive');
$g = $GATE($MIN, 'access'); t($g['ok'] === false && $g['reason'] === 'age', 'gate access: „unter 18“ (Altersfrage) → age');
$g = $GATE(987654321, 'access'); t($g['ok'] === false && $g['reason'] === 'unknown', 'gate access: unbekanntes Konto → unknown');
$g = $call('gate.check', ['sub' => (string)$A, 'area' => 'gibts-nicht'])['j']; t(($g['error'] ?? '') === 'bad_area' && ($g['ok'] ?? true) === false, 'gate: unbekannter Bereich → bad_area');
$g = $call('gate.check', ['sub' => (string)$A])['j']; t(($g['error'] ?? '') === 'bad_area', 'gate: ohne Bereich → bad_area');
$g = $GATE($A, 'write'); t($g['ok'] === true, 'gate write: ok');
set_setting('maintenance', '1'); $g = $GATE($A, 'write'); $a2 = $GATE($A, 'access'); set_setting('maintenance', '0');
t($g['ok'] === false && $g['reason'] === 'maintenance' && $a2['ok'] === true, 'gate write: bei Wartung nein (Lesen/Anmelden bleibt)');
t($GATE($MOD, 'moderate')['ok'] === true && $GATE($B, 'moderate')['reason'] === 'forbidden' && $GATE($MOD0, 'moderate')['reason'] === 'twofa', 'gate moderate: nur mit Recht + 2FA (ohne 2FA → twofa)');
t($GATE($ADM, 'admin')['ok'] === true && $GATE($MOD, 'admin')['reason'] === 'forbidden' && $GATE($BAN, 'admin')['ok'] === false, 'gate admin: nur system.manage + 2FA, nie für Gebannte');
$gi = $GATE($A, 'internal_peers'); t($gi['ok'] === false && $gi['reason'] === 'not_available', 'gate internal_peers: vorgesehener Haken, immer nein');
// 18+-Tor (neutral)
$g = $GATE($B, 'adult'); t($g['ok'] === true && $g['reason'] === '', 'gate adult: Verified 18+ (manuell), NSFW an → ok');
$g = $GATE($A, 'adult'); t($g['ok'] === false && $g['reason'] === 'denied', 'gate adult: unverifiziertes Konto → nein, Grund nur „denied“');
$g2 = $GATE($NA, 'adult'); t($g2['ok'] === false && $g2['reason'] === 'no_access', 'gate adult: ohne Zugang gilt der Zugangs-Grund (kein 18+-Hinweis)');
t(!in_array($GATE($A, 'adult')['reason'], ['unverified', 'not_verified', 'nsfw_off', 'panic', 'lever', 'age18'], true), 'gate adult: Grund verrät nie den 18+-Stand');
set_setting('discord_nsfw_off', '1'); $g = $GATE($B, 'adult'); $s = $call('state.get')['j'];
t($g['ok'] === false && $g['reason'] === 'denied' && $s['panic'] === true && $s['adult_off'] === true, 'Not-Aus: gate adult nein (Grund unverändert „denied“), state panic + adult_off');
t($GATE($B, 'access')['ok'] === true && $GATE($B, 'write')['ok'] === true, 'Not-Aus sperrt nur 18+, nicht den allgemeinen Betrieb');
set_setting('discord_nsfw_off', '');
t($GATE($B, 'adult')['ok'] === true && $call('state.get')['j']['panic'] === false, 'Not-Aus aus: gate adult wieder ok');
set_setting(HB18_KEY, '1');   // Stufe 1 „Nur noch Team“
$s = $call('state.get')['j'];
t($GATE($B, 'adult')['ok'] === false && $GATE($B, 'adult')['reason'] === 'denied', 'Hebel Stufe 1: verifiziertes Nicht-Team-Konto → gate adult nein');
t($GATE($TV, 'adult')['ok'] === true, 'Hebel Stufe 1: verifiziertes Team-Konto → gate adult ok');
t($s['adult_off'] === true && $s['panic'] === false, 'Hebel Stufe 1: state adult_off true (kein Not-Aus)');
t($GATE($B, 'access')['ok'] === true, 'Hebel Stufe 1 ändert nichts am allgemeinen Zugang');
set_setting(HB18_KEY, '3'); t($GATE($A, 'adult')['ok'] === false && $GATE($B, 'adult')['ok'] === true && $call('state.get')['j']['adult_off'] === false, 'Hebel Stufe 3 öffnet nie Inhalte für Unverifizierte');
set_setting(HB18_KEY, '2'); t($GATE($B, 'adult')['ok'] === true && $call('state.get')['j']['adult_off'] === false, 'Hebel Stufe 2 (Standard): ok');
$db->prepare('DELETE FROM settings WHERE key = ?')->execute([HB18_KEY]);
t((int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'GhostSocials: 18+-Tor'") >= 1, '18+-Tor-Entscheidungen stehen im 18+-Protokoll');
t((int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'GhostSocials: 18+-Tor' AND detail <> 'ja' AND detail <> 'nein'") === 0, '… nur als „ja/nein“, nie mit Gründen');
$cntBefore = (int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'GhostSocials: 18+-Tor'");
for ($i = 0; $i < 5; $i++) $GATE($B, 'adult');
t((int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'GhostSocials: 18+-Tor'") === $cntBefore, '… gleiches Ergebnis desselben Kontos wird nicht in Serie protokolliert');
// kein Hebel-Umgehen über Bann
$g = $GATE($BAN, 'adult'); t($g['ok'] === false, 'gebanntes (auch verifiziertes) Konto: gate adult nein');

// ---------- state.get ----------
$s = $call('state.get')['j'];
t(array_keys($s) === ['t', 'n', 'ts', 'act', 'ok', 'maintenance', 'panic', 'adult_off', 'version'] && $s['maintenance'] === false && $s['panic'] === false && $s['adult_off'] === false && $s['version'] === 1, 'state.get: nur Wahrheitswerte + Version');
set_setting('maintenance', '1'); t($call('state.get')['j']['maintenance'] === true, 'state.get: Wartung an'); set_setting('maintenance', '0');

// ---------- perm.check ----------
t($call('perm.check', ['sub' => (string)$MOD, 'perm' => 'social.moderate'])['j']['ok'] === true, 'perm.check: Moderator mit 2FA → ok');
t($call('perm.check', ['sub' => (string)$MOD0, 'perm' => 'social.moderate'])['j']['ok'] === false, 'perm.check: Moderator ohne 2FA → nein');
t($call('perm.check', ['sub' => (string)$A, 'perm' => 'social.moderate'])['j']['ok'] === false && $call('perm.check', ['sub' => (string)$A, 'perm' => 'social.access'])['j']['ok'] === true, 'perm.check: Recht fehlt → nein, social.access → ja');
t($call('perm.check', ['sub' => (string)$ADM, 'perm' => 'system.manage'])['j']['ok'] === true && $call('perm.check', ['sub' => (string)$A, 'perm' => 'system.manage'])['j']['ok'] === false, 'perm.check: system.manage nur mit Recht + 2FA');
t($call('perm.check', ['sub' => (string)$BAN, 'perm' => 'social.access'])['j']['ok'] === false, 'perm.check: gebanntes Konto → nein');
t($call('perm.check', ['sub' => (string)$INA, 'perm' => 'social.access'])['j']['ok'] === false, 'perm.check: deaktiviertes Konto → nein');
t(($call('perm.check', ['sub' => (string)$A, 'perm' => 'adult.moderate'])['j']['error'] ?? '') === 'unknown_perm' && ($call('perm.check', ['sub' => (string)$A, 'perm' => 'nsfw.browse'])['j']['error'] ?? '') === 'unknown_perm', 'perm.check: nur die feste Liste (18+-Rechte nie)');
t(($call('perm.check', ['sub' => (string)$A])['j']['error'] ?? '') === 'unknown_perm' && ($call('perm.check', ['perm' => 'social.access'])['j']['error'] ?? '') === 'bad_sub', 'perm.check: ohne perm/sub → Fehler');
t($call('perm.check', ['sub' => (string)$MOD, 'perm' => 'social.moderate'])['j']['ok'] === true && array_keys($call('perm.check', ['sub' => (string)$A, 'perm' => 'social.access'])['j']) === ['t', 'n', 'ts', 'act', 'ok'], 'perm.check: Antwort nur {ok} (+ feste Felder)');

// ---------- audit.write ----------
$a = $call('audit.write', ['sub' => (string)$MOD, 'action' => 'mod.suspend', 'target' => 'Konto @x@fern.example', 'meta' => ['reason' => 'Spam', 'n' => 3, 'ok' => true]]);
$aid = (int)($a['j']['id'] ?? 0);
t($a['code'] === 200 && $aid > 0 && $bound($a), 'audit.write: id zurück, signiert');
$row = $db->prepare('SELECT * FROM audit_log WHERE id = ?'); $row->execute([$aid]); $row = $row->fetch(PDO::FETCH_ASSOC);
t($row && $row['action'] === 'GhostSocials: mod.suspend' && (int)$row['user_id'] === $MOD && $row['username'] === 'szm' . $sfx && $row['level'] === 'info' && str_contains($row['detail'], 'Konto @x@fern.example') && str_contains($row['detail'], 'Spam') && $row['agent'] === 'sozapi', 'audit.write: Eintrag im Protokoll der Webseite (Konto, Aktion, Ziel, Meta, Herkunft)');
$a = $call('audit.write', ['action' => 'sys.start', 'target' => 'x', 'level' => 'security']); t($a['code'] === 200 && (int)$one('SELECT user_id FROM audit_log WHERE id = ?', [(int)$a['j']['id']]) === 0 && $one('SELECT level FROM audit_log WHERE id = ?', [(int)$a['j']['id']]) === 'security', 'audit.write: ohne Konto = Systemeintrag, Stufe security');
$a = $call('audit.write', ['sub' => '987654321', 'action' => 'x.y', 'target' => '']); t($a['code'] === 200 && (int)$one('SELECT user_id FROM audit_log WHERE id = ?', [(int)$a['j']['id']]) === 0, 'audit.write: unbekanntes Konto → Systemeintrag (kein Fremdschlüssel-Fehler)');
foreach ([['action' => 'Bad Action'], ['action' => 'x'], ['action' => '../../etc'], ['action' => str_repeat('a', 65)], ['action' => 5], ['action' => 'ok.x', 'level' => 'critical'], ['action' => 'ok.x', 'target' => ['a']], ['action' => 'ok.x', 'meta' => 'text'],
         ['action' => 'ok.x', 'meta' => ['Bad Key' => 1]], ['action' => 'ok.x', 'meta' => ['k' => ['verschachtelt']]], ['action' => 'ok.x', 'meta' => array_fill_keys(array_map(fn($i) => 'k' . $i, range(1, 13)), 1)]] as $badIn) {
    $x = $call('audit.write', ['sub' => (string)$A] + $badIn); if ($x['code'] !== 400 || ($x['j']['ok'] ?? true) !== false) { t(false, 'audit.write: ungültige Eingabe muss abgelehnt werden: ' . json_encode($badIn)); break; }
}
t(true, 'audit.write: ungültige Aktion/Stufe/Ziel/Meta werden abgelehnt (400)');
$x = $call('audit.write', ['sub' => (string)$A, 'action' => 'ok.x', 'target' => "Zeile1\nZeile2\x07" . str_repeat('Ü', 300)]); $dtl = (string)$one('SELECT detail FROM audit_log WHERE id = ?', [(int)$x['j']['id']]);
t($x['code'] === 200 && !preg_match('/[\x00-\x1f]/', $dtl) && mb_strlen($dtl) <= 120, 'audit.write: Steuerzeichen raus, Ziel ≤ 120 Zeichen');
$x = $call('audit.write', ['sub' => (string)$A, 'action' => 'ok.x', 'meta' => array_fill_keys(array_map(fn($i) => 'k' . $i, range(1, 12)), str_repeat('v', 100))]); t(($x['j']['error'] ?? '') === 'bad_meta', 'audit.write: Meta > 400 Zeichen → abgelehnt');
// Begrenzung: 60/min je Konto
$RL = $NOW + 3600;   // eigenes Minutenfenster, damit frühere Aufrufe nicht mitzählen
$last = null; $okc = 0;
for ($i = 0; $i < 65; $i++) { $last = $call('audit.write', ['sub' => (string)$B, 'action' => 'rate.test', 'target' => 't' . $i], ['now' => $RL]); if (($last['j']['ok'] ?? false) === true) $okc++; }
t($okc === SOZAPI_AUDIT_RATE_SUB && $last['code'] === 429 && ($last['j']['error'] ?? '') === 'rate_limited' && $last['sig'] !== '' && ($last['j']['n'] ?? '') === $last['req']['n'], 'audit.write: 60 je Konto und Minute, danach 429 rate_limited (signiert)');
$o = $call('audit.write', ['sub' => (string)$ADM, 'action' => 'rate.other', 'target' => 'x'], ['now' => $RL]); t($o['code'] === 200, 'audit.write: anderes Konto im selben Fenster noch erlaubt');
$o = $call('audit.write', ['sub' => (string)$B, 'action' => 'rate.next', 'target' => 'x'], ['now' => $RL + 61]); t($o['code'] === 200, 'audit.write: nächstes Minutenfenster wieder frei');
$RL2 = $NOW + 7200; $okc = 0; $subs = [$A, $B, $MOD, $ADM, $TV, $MOD0, $NA, $BAN, $INA, $EXP, $MIN];
for ($i = 0; $i < 620; $i++) { $x = $call('audit.write', ['sub' => (string)$subs[$i % count($subs)], 'action' => 'rate.all', 'target' => 't'], ['now' => $RL2]); if (($x['j']['ok'] ?? false) === true) $okc++; }
t($okc === SOZAPI_AUDIT_RATE_ALL, 'audit.write: insgesamt 600 je Minute');
// club.* (R7: umgesetzt; ausführliche Tests in clubfedi_test.php)
$x = $call('club.list'); t($x['code'] === 200 && $bound($x) && ($x['j']['clubs'] ?? null) === [] && array_key_exists('next', $x['j']), 'club.list: umgesetzt – ohne eingeschaltete Clubs leer (200, signiert, gebunden)');
$x = $call('club.events', ['club' => 1]); t($x['code'] === 200 && $bound($x) && ($x['j']['eligible'] ?? null) === false && ($x['j']['events'] ?? null) === [], 'club.events: unbekannter/nicht berechtigter Club → eligible false, keine Events');
$x = $call('club.events', ['club' => 'x']); t($x['code'] === 400 && ($x['j']['error'] ?? '') === 'bad_club', 'club.events: ungültiger Club → 400 bad_club');
// Fehler in der Verarbeitung → fail closed, signiert, ohne Einzelheiten
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/sozapi.php');
t(str_contains($src, "'internal'") && str_contains($src, 'catch (Throwable $e)'), 'Quelle: Ausnahme → internal (kein Text der Ausnahme in der Antwort)');

// ---------- Senden: Webseite → GhostSocials ----------
/** Attrappe von GhostSocials (Rails): prüft Signatur der Webseite, antwortet gebunden und signiert */
$soz = function (array $o = []) use ($keyTo, $keyFrom, &$NOW) {
    return function (string $url, string $body, array $headers) use ($o, $keyTo, $keyFrom, &$NOW): array {
        $h = []; foreach ($headers as $line) { [$k, $v] = explode(': ', $line, 2); $h[strtolower($k)] = $v; }
        $GLOBALS['__soz_last'] = ['url' => $url, 'body' => $body, 'headers' => $h];
        if (isset($o['fail'])) return [0, false, []];
        $secret = $o['secret'] ?? SECRET_A; $kid = $o['kid'] ?? 'k1';
        if (!sozapi_sig_ok($body, $h['x-gn-sig'] ?? '', $keyFrom($secret))) return [401, '{"ok":false}', []];
        $q = json_decode($body, true);
        $resp = ['t' => 'r', 'n' => $o['n'] ?? $q['n'], 'ts' => $o['ts'] ?? $q['ts'], 'act' => $o['act'] ?? $q['act'], 'ok' => $o['ok'] ?? true];
        $raw = sozapi_json($resp);
        $sig = $o['sig'] ?? sozapi_sign($raw, $o['key'] ?? $keyTo($secret));
        if (isset($o['nosig'])) return [200, $raw, []];
        return [$o['code'] ?? 200, $raw, ['X-GN-Sig' => $sig, 'x-gn-kid' => $o['rkid'] ?? $kid]];
    };
};
$GLOBALS['sozapi_transport'] = $soz();
$r = sozapi_call('ping', [], $NOW);
t(($r['ok'] ?? false) === true && $GLOBALS['__soz_last']['url'] === 'http://127.0.0.1:18999/siteapi' && ($GLOBALS['__soz_last']['headers']['x-gn-kid'] ?? '') === 'k1', 'sozapi_call: gültige gebundene Antwort wird angenommen; Ziel fest <URL>/siteapi, kid gesendet');
$q = json_decode($GLOBALS['__soz_last']['body'], true);
t(($q['t'] ?? '') === 'q' && ($q['act'] ?? '') === 'ping' && preg_match('/^[0-9a-f]{32}$/', (string)$q['n']) && $q['ts'] === $NOW, 'Anfrage an GhostSocials: t=q, act, ts, n (128 Bit) im Körper');
$r1 = (json_decode((function () use ($soz) { sozapi_call('ping', [], time()); return $GLOBALS['__soz_last']['body']; })(), true))['n']; $r2 = (json_decode((function () { sozapi_call('ping', [], time()); return $GLOBALS['__soz_last']['body']; })(), true))['n'];
t($r1 !== $r2, 'jede Anfrage hat eine neue Einmal-Nummer');
$expectFail = function (array $o, string $why) use ($soz, &$NOW) {
    $GLOBALS['sozapi_transport'] = $soz($o);
    try { sozapi_call('user.changed', ['sub' => '5', 'field' => 'ban'], $NOW); return t(false, $why); } catch (SozapiClientError $e) { return t(true, $why); }
};
$expectFail(['nosig' => 1], 'Antwort ohne Signatur → abgelehnt (fail closed)');
$expectFail(['n' => str_repeat('a', 32)], 'Antwort mit fremder Einmal-Nummer → abgelehnt');
$expectFail(['act' => 'ping'], 'Antwort für eine andere Aktion → abgelehnt');
$expectFail(['ts' => $NOW - 500], 'zu alte Antwort → abgelehnt');
$expectFail(['ts' => $NOW + 500], 'Antwort aus der Zukunft → abgelehnt');
$expectFail(['key' => $keyFrom(SECRET_A)], 'Antwort mit dem Schlüssel der falschen Richtung signiert → abgelehnt');
$expectFail(['sig' => str_repeat('A', 43)], 'Antwort mit falscher Signatur → abgelehnt');
$expectFail(['rkid' => 'k0'], 'Antwort mit anderer Schlüssel-Kennung → abgelehnt');
$expectFail(['ok' => false], 'Antwort ok=false → abgelehnt');
$expectFail(['code' => 500], 'HTTP 500 → abgelehnt');
$expectFail(['secret' => SECRET_B], 'Antwort mit anderem Geheimnis → abgelehnt');
$GLOBALS['sozapi_transport'] = $soz(['fail' => 1]);
try { sozapi_call('ping', [], $NOW); t(false, 'Übertragungsfehler'); } catch (SozapiClientError $e) { t($e->transport === true, 'Übertragungsfehler wird als solcher gemeldet (transport = true)'); }
$GLOBALS['sozapi_transport'] = $soz();
try { sozapi_call('user.get', ['sub' => '1'], $NOW); t(false, 'nur feste Aktionen'); } catch (SozapiClientError $e) { t(true, 'nur feste ausgehende Aktionen (user.get nicht senden)'); }
t(sozapi_url_clean('https://social.example.org') !== '' && !str_contains($src, 'CURLOPT_FOLLOWLOCATION => true') && str_contains($src, 'CURLOPT_FOLLOWLOCATION => false') && str_contains($src, "CURLOPT_PROXY => ''") && str_contains($src, 'CURLOPT_SSL_VERIFYPEER => true'), 'Transport: keine Weiterleitungen, kein Proxy, Zertifikatsprüfung an');
putenv('GN_SOZAPI_SECRET'); sozapi_cfg(true);
try { sozapi_call('ping', [], $NOW); t(false, 'ohne Schlüssel'); } catch (SozapiClientError $e) { t(!$e->transport, 'ohne Konfiguration: kein Aufruf'); }
putenv('GN_SOZAPI_SECRET=' . SECRET_A); sozapi_cfg(true);

// ---------- Warteschlange, Haken, Abgleich ----------
$db->exec('DELETE FROM sozapi_outbox'); $db->exec('DELETE FROM sozapi_fp');
t(sozapi_enqueue('user.changed', ['sub' => '5', 'field' => 'ban'], 'u5:ban') && sozapi_enqueue('user.changed', ['sub' => '5', 'field' => 'ban'], 'u5:ban') && (int)$one('SELECT COUNT(*) FROM sozapi_outbox WHERE done = 0') === 1, 'Warteschlange: gleicher offener Auftrag wird nicht doppelt eingereiht');
t(!sozapi_enqueue('user.changed', ['sub' => 'abc', 'field' => 'ban']) && !sozapi_enqueue('user.changed', ['sub' => '5', 'field' => 'passwort']) && !sozapi_enqueue('state.changed', ['field' => 'x']) && !sozapi_enqueue('user.get', ['sub' => '5']) && (int)$one('SELECT COUNT(*) FROM sozapi_outbox') === 1, 'Warteschlange: ungültige Aufträge werden nicht eingereiht');
$GLOBALS['sozapi_transport'] = $soz(['fail' => 1]);
[$ok, $bad] = sozapi_flush(20, $NOW);
$job = $db->query('SELECT * FROM sozapi_outbox')->fetch(PDO::FETCH_ASSOC);
t($ok === 0 && $bad === 1 && (int)$job['tries'] === 1 && (int)$job['next_try'] > $NOW && (int)$job['done'] === 0, 'Senden schlägt fehl → Auftrag bleibt, Wiederholung mit Wartezeit');
[$ok, $bad] = sozapi_flush(20, $NOW + 1); t($ok === 0 && $bad === 0, 'vor Ablauf der Wartezeit wird nicht erneut gesendet');
$GLOBALS['sozapi_transport'] = $soz();
[$ok, $bad] = sozapi_flush(20, $NOW + 3600); $job = $db->query('SELECT * FROM sozapi_outbox')->fetch(PDO::FETCH_ASSOC);
t($ok === 1 && (int)$job['done'] > 0 && $job['err'] === '', 'Gegenstelle antwortet → Auftrag erledigt');
$sent = json_decode($GLOBALS['__soz_last']['body'], true); t(($sent['act'] ?? '') === 'user.changed' && ($sent['sub'] ?? '') === '5' && ($sent['field'] ?? '') === 'ban' && count($sent) === 6, 'gesendet wird nur sub + field (sonst nichts)');
$db->exec('DELETE FROM sozapi_outbox'); sozapi_enqueue('state.changed', ['field' => 'panic'], 's:panic');
$GLOBALS['sozapi_transport'] = $soz(['fail' => 1]); sozapi_flush(20, $NOW); $db->prepare('UPDATE sozapi_outbox SET created = ?')->execute([$NOW - SOZAPI_OUT_GIVE_UP - 10]); sozapi_flush(20, $NOW + 7200);
t((int)$one('SELECT done FROM sozapi_outbox') === -1 && str_contains((string)$one('SELECT err FROM sozapi_outbox'), 'aufgegeben'), 'nach 3 Tagen ohne Erfolg → aufgegeben (sichtbar, nicht still verworfen)');
$GLOBALS['sozapi_transport'] = $soz();
// Haken
$db->exec('DELETE FROM sozapi_outbox'); $db->exec('DELETE FROM sozapi_fp');
sozapi_user_changed($A, 'ban'); t((int)$one('SELECT COUNT(*) FROM sozapi_outbox') === 1 && (string)$one('SELECT dedupe FROM sozapi_outbox') === 'u' . $A . ':ban', 'Haken user_changed: Konto mit social.access → eingereiht');
$db->exec('DELETE FROM sozapi_outbox'); sozapi_user_changed($NA, 'ban'); sozapi_user_changed(0, 'ban'); sozapi_user_changed($A, 'quatsch'); t((int)$one('SELECT COUNT(*) FROM sozapi_outbox') === 0, 'Haken: Konto ohne social.access / ungültiges Feld → nichts');
user_bump_sessions($B); t((int)$one("SELECT COUNT(*) FROM sozapi_outbox WHERE dedupe = ?", ['u' . $B . ':sessions']) === 1, 'user_bump_sessions (Sitzungen beendet bei Bann/Rollen-/Rechtewechsel) meldet user.changed');
$db->exec('DELETE FROM sozapi_outbox');
sozapi_state_changed('panic'); sozapi_state_changed('lever'); sozapi_state_changed('maintenance'); sozapi_state_changed('quatsch'); t((int)$one('SELECT COUNT(*) FROM sozapi_outbox') === 3, 'Haken state_changed: Not-Aus, 18+-Sperre, Wartung eingereiht');
$db->exec('DELETE FROM sozapi_outbox');
$hb = ['inc/modules/botlink.php' => "sozapi_state_changed('panic')", 'inc/modules/hebel18.php' => "sozapi_state_changed('lever')", 'inc/modules/admindev.php' => "sozapi_state_changed('maintenance')", 'inc/modules/freigabe.php' => "sozapi_state_changed('maintenance')", 'admin.php' => "sozapi_state_changed('maintenance')",
       'inc/core/auth.php' => "sozapi_user_changed(\$uid, 'sessions')", 'inc/core/roles.php' => "sozapi_user_changed(\$uid, 'roles')", 'inc/modules/bans.php' => "sozapi_user_changed(\$uid, 'ban')", 'inc/modules/konto_loeschen.php' => "sozapi_user_changed((int)\$x['uid'], kdl_sozial_feld("];
t(substr_count((string)file_get_contents(__DIR__ . '/../../admin.php'), 'konto_loeschen($u)') === 2 && str_contains((string)file_get_contents(__DIR__ . '/../../inc/modules/konto_loeschen.php'), "sozapi_user_changed((int)\$x['uid'], kdl_sozial_feld("), 'Haken: beide Lösch-Wege der Zentrale (einzeln + Sammelaktion) melden user.changed deleted');
$miss = []; foreach ($hb as $f => $needle) if (!str_contains((string)file_get_contents(__DIR__ . '/../../' . $f), $needle)) $miss[] = $f;
t(!$miss, 'Haken sind an Bann, Rollen, Sitzungen, Not-Aus, 18+-Sperre und Wartung angeschlossen' . ($miss ? ' – fehlt: ' . implode(', ', $miss) : ''));
// Hook am Not-Aus wirklich ausführen
$db->exec('DELETE FROM sozapi_outbox'); try { require_once __DIR__ . '/../../inc/modules/botlink.php'; botlink_nsfw_set(false, ['id' => $O, 'username' => 'x']); botlink_nsfw_set(true, ['id' => $O, 'username' => 'x']); } catch (Throwable $e) { /* Bot nicht erreichbar – egal */ }
t((int)$one("SELECT COUNT(*) FROM sozapi_outbox WHERE dedupe = 's:panic'") === 1, 'Not-Aus umschalten (botlink_nsfw_set) reiht state.changed ein');
set_setting('discord_nsfw_off', '');
// Abgleich
$db->exec('DELETE FROM sozapi_outbox'); $db->exec('DELETE FROM sozapi_fp'); set_setting('sozapi_cursor', '0');
$q = sozapi_reconcile(500, $NOW);
t($q === 0 && (int)$one('SELECT COUNT(*) FROM sozapi_fp WHERE uid = ?', [$A]) === 1 && (int)$one('SELECT COUNT(*) FROM sozapi_fp WHERE uid = ?', [$NA]) === 0, 'Abgleich: erster Lauf hält den Stand still fest (nur Konten mit social.access), kein Auftragsregen');
sozapi_reconcile(500, $NOW); t((int)$one('SELECT COUNT(*) FROM sozapi_outbox') === 0, 'Abgleich: nichts geändert → nichts gemeldet');
$db->prepare('UPDATE users SET display_name = ? WHERE id = ?')->execute(['Anna Neu', $A]);
$rid2 = $mkrole(['social.access']); $db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$B, $rid2]);   // Rolle ohne Hook gesetzt
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$R_FED, 'federation.moderate']);        // Rechte der Rolle ohne Hook geändert
set_setting('sozapi_cursor', '0'); $q = sozapi_reconcile(500, $NOW);
$f = $db->query('SELECT dedupe FROM sozapi_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
t(in_array('u' . $A . ':name', $f, true) && in_array('u' . $B . ':roles', $f, true) && in_array('u' . $TV . ':perms', $f, true) && $q === count($f), 'Abgleich: Namens-, Rollen- und Rechte-Änderungen ohne Haken werden erkannt und gemeldet');
$db->prepare('DELETE FROM user_roles WHERE user_id = ?')->execute([$EXP]); $db->prepare('UPDATE users SET active = 1, expires_at = NULL WHERE id = ?')->execute([$EXP]);
$db->exec('DELETE FROM sozapi_outbox'); set_setting('sozapi_cursor', '0'); sozapi_reconcile(500, $NOW);
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$B]); $db->exec('DELETE FROM sozapi_outbox'); set_setting('sozapi_cursor', '0'); sozapi_reconcile(500, $NOW); sozapi_reconcile(500, $NOW);
t((int)$one("SELECT COUNT(*) FROM sozapi_outbox WHERE dedupe = ?", ['u' . $B . ':deleted']) === 1 && (int)$one('SELECT COUNT(*) FROM sozapi_fp WHERE uid = ?', [$B]) === 0, 'Abgleich: gelöschtes Konto → user.changed deleted, Abbild entfernt');
$db->exec('DELETE FROM sozapi_outbox'); set_setting('sozapi_cursor', '0'); sozapi_reconcile(500, $NOW); sozapi_user_changed($A, 'deleted');
t((int)$one("SELECT COUNT(*) FROM sozapi_outbox WHERE dedupe = ?", ['u' . $A . ':deleted']) === 1 && (int)$one('SELECT COUNT(*) FROM sozapi_fp WHERE uid = ?', [$A]) === 0, 'Haken deleted: eingereiht, Abbild entfernt (kein zweites „deleted“ durch den Abgleich)');
$tk = sozapi_task(); t(is_string($tk) && str_contains($tk, 'gesendet'), 'Aufgabe sozapi läuft: ' . $tk);
t(isset(TASKS['sozapi']) && task_conf('sozapi')['every'] === 1 && task_conf('sozapi')['on'] && is_string(task_run('sozapi')), 'Aufgabe „sozapi“: im Planer, jede Minute, task_run funktioniert');
$p = sozapi_ping(); $st = sozapi_status();
t($p['ok'] === true && $st['ping_ok'] === true && $st['ping_ts'] > 0 && $st['kid'] === 'k1' && $st['configured'] && $st['url_set'], 'ping: Ergebnis wird für die Zentrale festgehalten');
// ohne Konfiguration: Haken tun nichts und legen nichts an
putenv('GN_SOZAPI_SECRET'); sozapi_cfg(true); $db->exec('DELETE FROM sozapi_outbox');
sozapi_user_changed($A, 'ban'); sozapi_state_changed('panic'); t((int)$one('SELECT COUNT(*) FROM sozapi_outbox') === 0 && sozapi_task() === 'nicht eingerichtet' && sozapi_reconcile() === 0 && sozapi_flush() === [0, 0], 'nicht eingerichtet: Haken, Aufgabe, Abgleich und Senden tun nichts');
putenv('GN_SOZAPI_SECRET=' . SECRET_A); sozapi_cfg(true);

// ---------- Zentrale: Karte ----------
$html = sv_sozapi_card(true);
t(str_contains($html, 'GhostSocials') && str_contains($html, 'k1') && str_contains($html, '127.0.0.1:18999') && str_contains($html, 'sozapi_ping'), 'Karte: Verbindung, Kennung, Ziel, „ping jetzt“');
t(!str_contains($html, SECRET_A) && !str_contains($html, SECRET_B) && !str_contains($html, bin2hex($keyTo(SECRET_A))) && !str_contains($html, bin2hex($keyFrom(SECRET_A))), 'Karte: nie ein Geheimnis oder abgeleiteter Schlüssel im HTML');
t(!str_contains(sv_sozapi_card(false), 'sozapi_ping'), 'Karte: ohne Recht kein Knopf');
putenv('GN_SOZAPI_SECRET'); sozapi_cfg(true); t(str_contains(sv_sozapi_card(true), 'Nicht eingerichtet') && !str_contains(sv_sozapi_card(true), 'sozapi_ping'), 'Karte ohne Einrichtung: Hinweis, kein Knopf'); putenv('GN_SOZAPI_SECRET=' . SECRET_A); sozapi_cfg(true);
t(isset(MSTDN_ADMIN_ACTIONS['sozapi_ping']) && MSTDN_ADMIN_ACTIONS['sozapi_ping'] === 'system.manage', 'Admin-Aktion „sozapi_ping“ braucht system.manage');
$srvTab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php'); t(str_contains($srvTab, 'sv_sozapi_card('), 'Karte hängt in Zentrale → Dienste → GhostSocials');

// ---------- report.adult (R5d): nur rid + cnt, Liste nur für wirksamen 18+-Moderator ----------
$ra = fn(array $d, array $o = []) => $call('report.adult', $d, $o);
$ok1 = $ra(['rid' => 4711, 'cnt' => 2]);
t($ok1['code'] === 200 && ($ok1['j']['ok'] ?? false) === true && $bound($ok1), 'report.adult: gültig → 200, signiertes ok');
$rw = $db->prepare('SELECT cnt, first_ts, last_ts FROM sozapi_adult_reports WHERE rid = ?'); $rw->execute([4711]); $row = $rw->fetch(PDO::FETCH_ASSOC); $rw->closeCursor();
t($row && (int)$row['cnt'] === 2 && (int)$row['first_ts'] === $NOW && (int)$row['last_ts'] === $NOW, 'report.adult: Zeile je Meldung angelegt');
$NOW += 10; $ok2 = $ra(['rid' => 4711, 'cnt' => 5]);
t($ok2['code'] === 200 && (int)$one('SELECT COUNT(*) FROM sozapi_adult_reports WHERE rid = 4711') === 1 && (int)$one('SELECT cnt FROM sozapi_adult_reports WHERE rid = 4711') === 5
    && (int)$one('SELECT first_ts FROM sozapi_adult_reports WHERE rid = 4711') === $NOW - 10 && (int)$one('SELECT last_ts FROM sozapi_adult_reports WHERE rid = 4711') === $NOW, 'report.adult: zweiter Aufruf aktualisiert dieselbe Zeile (Upsert)');
$cntBefore = (int)$one('SELECT COUNT(*) FROM sozapi_adult_reports');
$badPayloads = [['rid' => '4712', 'cnt' => 1], ['rid' => 4712, 'cnt' => '1'], ['rid' => 4712, 'cnt' => 1.5], ['rid' => true, 'cnt' => 1], ['rid' => null, 'cnt' => 1],
    ['rid' => 0, 'cnt' => 1], ['rid' => -3, 'cnt' => 1], ['rid' => 4712, 'cnt' => 0], ['rid' => 4712, 'cnt' => -1], ['rid' => 4712, 'cnt' => 100001], ['rid' => 4712], ['cnt' => 1], [], ['rid' => [4712], 'cnt' => 1],
    ['rid' => 4712, 'cnt' => 1, 'extra' => 'x'], ['rid' => 4712, 'cnt' => 1, 'sub' => 1], ['rid' => 4712, 'cnt' => 1, 'sub' => 'abc'], ['rid' => 4712, 'cnt' => 1, 'sub' => ''], ['rid' => 4712, 'cnt' => 1, 'sub' => null], ['rid' => 4712, 'cnt' => 1, 'sub' => '1 OR 1'], ['rid' => 4712, 'cnt' => 1, 'text' => 'Inhalt'], ['rid' => 1e30, 'cnt' => 1]];
$badOk = true; foreach ($badPayloads as $bp) { $x = $ra($bp); if ($x['code'] !== 400 || ($x['j']['ok'] ?? true) !== false || ($x['j']['error'] ?? '') !== 'bad_payload' || !$bound($x)) { $badOk = false; echo "  zu Unrecht angenommen: " . json_encode($bp) . "\n"; } }
t($badOk && (int)$one('SELECT COUNT(*) FROM sozapi_adult_reports') === $cntBefore, 'report.adult: falsche Typen, Bereiche, fehlende und Zusatz-Felder → 400 bad_payload, nichts gespeichert');
$rawF = '{"t":"q","act":"report.adult","ts":' . $NOW . ',"n":"' . bin2hex(random_bytes(16)) . '","rid":4712.0,"cnt":1}';
$x = $ra([], ['raw' => $rawF]); t($x['code'] === 400 && ($x['j']['error'] ?? '') === 'bad_payload' && (int)$one('SELECT COUNT(*) FROM sozapi_adult_reports WHERE rid = 4712') === 0, 'report.adult: 4712.0 (Kommazahl auf der Leitung) → 400');
$x = $ra(['rid' => 4713, 'cnt' => 1], ['sig' => str_repeat('A', 43)]); t($x['code'] === 401 && $x['sig'] === '' && (int)$one('SELECT COUNT(*) FROM sozapi_adult_reports WHERE rid = 4713') === 0, 'report.adult: falsche Signatur → 401, nichts gespeichert');
$x = $ra(['rid' => 4713, 'cnt' => 1], ['secret' => SECRET_B]); t($x['code'] === 401 && (int)$one('SELECT COUNT(*) FROM sozapi_adult_reports WHERE rid = 4713') === 0, 'report.adult: Signatur mit fremdem Geheimnis → 401');
$x = $ra(['rid' => 4713, 'cnt' => 1], ['key' => $keyFrom(SECRET_A)]); t($x['code'] === 401, 'report.adult: Signatur der Gegenrichtung → 401');
$nn = bin2hex(random_bytes(16)); $x1 = $ra(['rid' => 4714, 'cnt' => 1], ['n' => $nn]); $x2 = $ra(['rid' => 4714, 'cnt' => 9], ['n' => $nn]);
t($x1['code'] === 200 && $x2['code'] === 403 && ($x2['j']['error'] ?? '') === 'replay' && (int)$one('SELECT cnt FROM sozapi_adult_reports WHERE rid = 4714') === 1, 'report.adult: Wiederholung (gleiche Einmal-Nummer) → 403 replay, Zeile unverändert');
$x = $ra(['rid' => 4715, 'cnt' => 1], ['ts' => $NOW - 500]); t($x['code'] === 403 && ($x['j']['error'] ?? '') === 'stale' && (int)$one('SELECT COUNT(*) FROM sozapi_adult_reports WHERE rid = 4715') === 0, 'report.adult: altes ts → 403 stale');
$plain = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action LIKE '%report.adult%' OR detail LIKE '%4711%'");
t($plain === 0, 'report.adult: das allgemeine Audit-Log enthält weder Aktion noch Meldungsnummer (nur „🔞 ***“)');

// Anzeige: nur adult.moderate + eigenes Verified 18+ (adult_mod_ok); sonst nichts im HTML
$R_AM = $mkrole(['social.access', 'adult.moderate'], 'AM'); $R_AM2 = $mkrole(['social.access', 'adult.moderate'], 'AM2');
$AM = auth_create('sza1' . $sfx, $PW, $R_AM, '18+-Moderatorin');     // Recht + Verified 18+
$AMN = auth_create('sza2' . $sfx, $PW, $R_AM2, '18+-Moderatorin ohne Verified');   // Recht, aber kein Verified 18+
$VNO = auth_create('sza3' . $sfx, $PW, $R_USER, 'Nur Verified');   // Verified 18+, aber kein Recht
$verify($AM); $verify($VNO);
$card = sv_sozapi_adult_card(user_load($AM));
t(str_contains($card, '#4711') && str_contains($card, 'gemeldete 18+-Beiträge') && str_contains($card, 'Wird in GhostSocials bearbeitet'), 'Anzeige: 18+-Moderatorin mit Verified 18+ sieht die Liste (Nummer, Hinweis)');
t(str_contains($card, '#4714') && preg_match('/<td>5<\/td>/', $card) === 1, 'Anzeige: Anzahl + Meldungen sichtbar');
t(!str_contains($card, 'Anna') && !str_contains($card, '@') && !str_contains($card, 'Inhalt'), 'Anzeige: keine Konten, kein Inhalt');
foreach (['ohne Recht (nur Verified 18+)' => user_load($VNO), 'Recht ohne eigenes Verified 18+' => user_load($AMN), 'normales Mitglied' => user_load($A), 'Moderator (social.moderate)' => user_load($MOD), 'Gast' => null] as $lbl => $vw) {
    t(sv_sozapi_adult_card($vw) === '' && sozapi_adult_reports_list($vw) === [], 'Anzeige: ' . $lbl . ' → nichts im HTML, leere Liste');
}
$pv = user_load($AM); $pv['preview'] = true; t(sv_sozapi_adult_card($pv) === '', 'Anzeige: „Ansicht als Rolle“ → nichts');
set_setting('discord_nsfw_off', '1'); t(sv_sozapi_adult_card(user_load($AM)) === '', 'Anzeige: Not-Aus → nichts, auch mit Recht + Verified 18+'); set_setting('discord_nsfw_off', '');
$db->prepare("UPDATE age_manual_acc SET status = 'widerrufen' WHERE user_id = ?")->execute([$AM]); t(sv_sozapi_adult_card(user_load($AM)) === '', 'Anzeige: Verified 18+ widerrufen → nichts sofort'); $verify($AM);
t(sv_sozapi_adult_card(user_load($AM)) !== '', 'Anzeige: wieder gültig → Liste da');
$srvTab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php'); t(str_contains($srvTab, 'sv_sozapi_adult_card('), 'Liste hängt in Zentrale → Dienste → GhostSocials');

// ---------- report.adult „urg“ (dringend): Feld, nie verloren, Karte, Protokoll, Hinweis, Nachholen, Not-Aus ----------
require_once __DIR__ . '/../../inc/modules/gwfmod.php';
require_once __DIR__ . '/../../inc/admin/meld18_tab.php';
$row = fn(int $rid) => (function () use ($db, $rid) { $s = $db->prepare('SELECT cnt, urgent, urgent_ts FROM sozapi_adult_reports WHERE rid = ?'); $s->execute([$rid]); $v = $s->fetch(PDO::FETCH_ASSOC); $s->closeCursor(); return $v ? array_map('intval', $v) : null; })();
$mails = function (int $uid) use ($db) { $s = $db->prepare('SELECT subject, body_text FROM inbox_mail WHERE user_id = ? AND subject = ?'); $s->execute([$uid, GWF_URGENT_SUBJECT]); $v = $s->fetchAll(PDO::FETCH_ASSOC); return $v; };
$logs = fn() => (int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'Dringende Meldung eingegangen'");
set_setting('gwf_schema', '0'); set_setting(GWF_ON_SETTING, '0');   // interne Ansicht nie eingerichtet/aus
$NOW = time(); $GLOBALS['__g18_now'] = $NOW; $db->exec('DELETE FROM sozapi_adult_reports');
$x = $ra(['rid' => 5000, 'cnt' => 1]); $y = $ra(['rid' => 5001, 'cnt' => 1, 'urg' => 0]);
t($x['code'] === 200 && $y['code'] === 200 && $row(5000)['urgent'] === 0 && $row(5001)['urgent'] === 0 && $mails($AM) === [] && $logs() === 0, 'urg fehlt / 0: gespeichert, nicht dringend, kein Hinweis, kein Protokoll');
t(gwf_urgent_retry() === 0 && task_run('teamhinweis') !== null && $mails($AM) === [], 'nichts Dringendes: nichts nachzuholen');
$junk = true; foreach (['1', '0', 2, -1, 1.5, true, false, null, [1], 'ja'] as $v) { $z = $ra(['rid' => 5002, 'cnt' => 1, 'urg' => $v]); if ($z['code'] !== 400 || ($z['j']['error'] ?? '') !== 'bad_payload') { $junk = false; echo '  angenommen: ' . json_encode($v) . "\n"; } }
t($junk && $row(5002) === null, 'urg: Müll (Text, bool, null, Liste, 2, -1, 1.5) → bad_payload, nichts gespeichert');
$u = $ra(['rid' => 5001, 'cnt' => 2, 'urg' => 1]);
t($u['code'] === 200 && ($u['j']['ok'] ?? false) === true && $bound($u) && $row(5001) === ['cnt' => 2, 'urgent' => 1, 'urgent_ts' => $NOW], 'urg=1 nach 0: wird dringend');
$m = $mails($AM);
t(count($m) === 1 && $mails($AMN) === [] && $mails($VNO) === [] && $mails($A) === [] && $mails($MOD) === [], 'Hinweis genau einmal an die wirksame 18+-Moderation (auch mit ausgeschalteter interner Ansicht)');
t($m && !preg_match('/18\+|🔞|NSFW|GhostSocials|5001|adult/iu', $m[0]['subject'] . ' ' . $m[0]['body_text']), 'Hinweis neutral: kein 18+, keine Nummer, kein Inhalt');
t($logs() === 1 && (int)$one("SELECT COUNT(*) FROM event_log WHERE action = 'Dringende Meldung eingegangen' AND (detail LIKE '%5001%' OR target LIKE '%5001%')") === 0, '18+-Protokoll: "Dringende Meldung eingegangen" ohne die GhostSocials-Nummer');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action LIKE '%Dringende Meldung%' AND detail LIKE '%5001%'") === 0, '… das allgemeine Audit-Log nennt die Nummer nicht');
$NOW += 2 * GWF_URGENT_GAP; $GLOBALS['__g18_now'] = $NOW; $t1 = $row(5001)['urgent_ts'];
$ra(['rid' => 5001, 'cnt' => 3, 'urg' => 1]); $ra(['rid' => 5001, 'cnt' => 4, 'urg' => 0]); $ra(['rid' => 5001, 'cnt' => 6]);
t($row(5001) === ['cnt' => 6, 'urgent' => 1, 'urgent_ts' => $t1], 'später urg=1/0/ohne: Anzahl aktuell, „dringend“ und Zeit bleiben');
t(count($mails($AM)) === 1 && $logs() === 1 && gwf_urgent_retry() === 0, '… kein zweiter Hinweis, kein zweiter Protokolleintrag');
// Karte: dringende zuerst, mit Wort und Symbol
$ra(['rid' => 5003, 'cnt' => 1]);
$list = sozapi_adult_reports_list(user_load($AM));
t((int)$list[0]['rid'] === 5001 && (int)$list[0]['urgent'] === 1 && (int)$list[1]['rid'] === 5003, 'Liste: dringend zuerst (auch wenn andere neuer sind)');
$card = sv_sozapi_adult_card(user_load($AM));
t(preg_match('/#warnung"><\/use><\/svg> DRINGEND/', $card) === 1 && str_contains($card, 'Dringend: 1 Meldung –') && strpos($card, '#5001') < strpos($card, '#5003') && substr_count($card, 'DRINGEND') === 1, 'Karte: deutlich mit Text + Symbol, nur bei der dringenden Zeile');
foreach ([user_load($VNO), user_load($AMN), user_load($MOD), null] as $vw) t(sv_sozapi_adult_card($vw) === '' && !str_contains(admin_gwf_html($vw), 'DRINGEND'), 'Karte/Meldungen-Tab: ohne wirksame 18+-Moderation nichts');
test_2fa_login($AM);
t(preg_match('/(?:#warnung"><\/use><\/svg>|▲) ?DRINGEND/', admin_gwf_html(user_load($AM))) === 1, 'Tab „Meldungen“: dringende GhostSocials-Meldung sichtbar');
// Bündelung + Nachholen
$T0 = $NOW; $db->exec('DELETE FROM gwf_notify'); $db->exec('DELETE FROM inbox_mail');
$ra(['rid' => 5004, 'cnt' => 1, 'urg' => 1]); $NOW += 60; $GLOBALS['__g18_now'] = $NOW; $ra(['rid' => 5005, 'cnt' => 1, 'urg' => 1]);
t(count($mails($AM)) === 1 && gwf_urgent_retry() === 0, 'zweite dringende Meldung in der Bündelzeit: noch kein Hinweis');
$NOW = $T0 + GWF_URGENT_GAP + 60; $GLOBALS['__g18_now'] = $NOW; set_setting('gwf_schema', '0'); task_run('teamhinweis');
t(count($mails($AM)) === 2, 'Aufgabe „teamhinweis“ holt nach (auch ohne gwf-Schema-Stand)');
$NOW += 5 * GWF_URGENT_GAP; $GLOBALS['__g18_now'] = $NOW; gwf_urgent_retry();
t(count($mails($AM)) === 2, '… genau einmal');
// Versand klappt nicht
$db->exec('DELETE FROM gwf_notify'); $db->exec('DELETE FROM inbox_mail'); $db->exec('ALTER TABLE inbox_mail RENAME TO inbox_mail_weg');
$f = $ra(['rid' => 5006, 'cnt' => 1, 'urg' => 1]);
$db->exec('ALTER TABLE inbox_mail_weg RENAME TO inbox_mail');
t($f['code'] === 200 && ($f['j']['ok'] ?? false) === true && $row(5006)['urgent'] === 1 && $mails($AM) === [], 'Versand klappt nicht: Aufruf trotzdem ok, gespeichert');
$NOW += 60; $GLOBALS['__g18_now'] = $NOW; gwf_urgent_retry();
t(count($mails($AM)) === 1, '… und wird nachgeholt');
// Not-Aus
$db->exec('DELETE FROM gwf_notify'); $db->exec('DELETE FROM inbox_mail'); set_setting('discord_nsfw_off', '1');
$p = $ra(['rid' => 5007, 'cnt' => 1, 'urg' => 1]);
t($p['code'] === 200 && ($p['j']['ok'] ?? false) === true && $row(5007)['urgent'] === 1 && $mails($AM) === [], 'Not-Aus: angenommen, kein Hinweis an die 18+-Moderation');
set_setting('discord_nsfw_off', ''); $NOW += 60; $GLOBALS['__g18_now'] = $NOW; task_run('teamhinweis'); if (!$mails($AM)) gwf_urgent_retry();
t(count($mails($AM)) === 1, 'nach dem Not-Aus nachgeholt');
// vorhandene Tabelle im alten Stand: Spalten kommen dazu, Daten bleiben
$db->exec('DROP TABLE sozapi_adult_reports');
$db->exec('CREATE TABLE sozapi_adult_reports (rid INTEGER PRIMARY KEY, cnt INTEGER NOT NULL DEFAULT 0, first_ts INTEGER NOT NULL DEFAULT 0, last_ts INTEGER NOT NULL DEFAULT 0)');
$db->exec('INSERT INTO sozapi_adult_reports (rid, cnt, first_ts, last_ts) VALUES (6000, 3, 1, ' . $NOW . ')'); set_setting('sozapi_schema', '2');
$script = $tmp . '/sub.php';
file_put_contents($script, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(' . var_export(json_encode($GLOBALS['__db_cfg'] ?? null), true) . ', true); if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' require ' . var_export(__DIR__ . '/../../inc/core/pages.php', true) . '; require ' . var_export(__DIR__ . '/../../inc/modules/sozapi.php', true) . '; sozapi_schema(); echo "ok:" . setting("sozapi_schema", "0");');
$procs = []; for ($i = 0; $i < 4; $i++) { $pp = null; $pr = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); $procs[] = [$pr, $pp]; }
$outs = []; foreach ($procs as [$pr, $pp]) { $outs[] = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); proc_close($pr); }
t($outs === array_fill(0, 4, 'ok:6'), 'Schema: vier gleichzeitige Aufrufe ergänzen die Spalten ohne Fehler (' . implode(' | ', array_unique($outs)) . ')');
t($row(6000) === ['cnt' => 3, 'urgent' => 0, 'urgent_ts' => 0] && (int)$one('SELECT done FROM sozapi_adult_reports WHERE rid = 6000') === 0, '… alte Zeile bleibt, nicht dringend, offen');
// nur die Bausteine von sozapi.php geladen (ohne Zentrale/Testumgebung): Hinweis kommt trotzdem an
$db->exec('DELETE FROM gwf_notify'); $db->exec('DELETE FROM inbox_mail');
file_put_contents($script, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); $c = json_decode(' . var_export(json_encode($GLOBALS['__db_cfg'] ?? null), true) . ', true); if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' require ' . var_export(__DIR__ . '/../../inc/core/pages.php', true) . '; require ' . var_export(__DIR__ . '/../../inc/modules/sozapi.php', true) . '; echo json_encode(sozapi_report_adult(["rid" => 6001, "cnt" => 1, "urg" => 1], time()));');
$pp = null; $pr = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); $out = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); proc_close($pr);
t($out === '{"ok":true}' && count($mails($AM)) === 1, 'eigenständiger Aufruf: alle nötigen Teile werden selbst geladen (' . substr($out, 0, 200) . ')');
// ---------- „done“: erledigt / wieder offen ----------
$db->exec('DELETE FROM sozapi_adult_reports'); $db->exec('DELETE FROM gwf_notify'); $db->exec('DELETE FROM inbox_mail');
$done = fn(int $rid) => (int)$one('SELECT done FROM sozapi_adult_reports WHERE rid = ' . $rid);
$step = function () use (&$NOW) { $NOW += 2 * GWF_URGENT_GAP; $GLOBALS['__g18_now'] = $NOW; };
$step(); test_2fa_login($AM); $base = gwf_open_count(user_load($AM)); $lg = $logs();
$junk = true; foreach (['1', 2, -1, 1.5, true, null, [0]] as $v) { $z = $ra(['rid' => 7000, 'cnt' => 1, 'done' => $v]); if ($z['code'] !== 400 || ($z['j']['error'] ?? '') !== 'bad_payload') { $junk = false; echo '  angenommen: ' . json_encode($v) . "\n"; } }
$c0 = $ra(['rid' => 7000, 'cnt' => 0]); $c1 = $ra(['rid' => 7000, 'cnt' => 0, 'done' => 0]);
t($junk && $c0['code'] === 400 && $c1['code'] === 400 && $row(7000) === null, 'done: Müll → bad_payload; cnt 0 ohne done=1 → bad_payload');
$ra(['rid' => 7001, 'cnt' => 2, 'urg' => 1]);
t(count($mails($AM)) === 1 && $done(7001) === 0 && gwf_open_count(user_load($AM)) === $base + 1, 'offen + dringend: Hinweis, Plakette zählt mit');
t(gwf_open_count(user_load($MOD)) === 0, 'Plakette: ohne wirksame 18+-Moderation 0');
$step(); $z = $ra(['rid' => 7001, 'cnt' => 0, 'done' => 1, 'urg' => 1]);
t($z['code'] === 200 && $done(7001) === 1 && $row(7001)['cnt'] === 0 && $row(7001)['urgent'] === 1 && count($mails($AM)) === 1, 'done=1 (cnt 0 erlaubt): erledigt, kein neuer Hinweis');
t(gwf_open_count(user_load($AM)) === $base && sozapi_urgent_latest() === 0, '… aus Plakette und Nachholen');
$db->exec('DELETE FROM gwf_notify'); t(gwf_urgent_retry() === 0, '… nichts nachzuholen');
$card = sv_sozapi_adult_card(user_load($AM));
t(!str_contains($card, 'DRINGEND') && !str_contains($card, 'Dringend:') && str_contains($card, '✓ Erledigt') && strpos($card, '✓ Erledigt') < strpos($card, '#7001') && !str_contains(admin_gwf_html(user_load($AM)), 'gemeldete 18+-Beiträge'), 'Karte: unter „Erledigt“, nicht hervorgehoben; Tab „Meldungen“ zeigt sie nicht');
$ra(['rid' => 7001, 'cnt' => 1]); $ra(['rid' => 7001, 'cnt' => 1, 'urg' => 1]);
t($done(7001) === 1 && count($mails($AM)) === 1, 'ohne done: Stand bleibt „erledigt“, auch mit urg=1');
$step(); $ra(['rid' => 7001, 'cnt' => 1, 'urg' => 1, 'done' => 0]);
t($done(7001) === 0 && count($mails($AM)) === 2 && $row(7001)['urgent_ts'] === $NOW && $logs() === $lg + 2, 'urg=1 + done=0 nach „erledigt“: wieder dringend, neuer Hinweis + Protokoll');
$step(); $ra(['rid' => 7001, 'cnt' => 1, 'urg' => 1, 'done' => 0]);
t(count($mails($AM)) === 2 && $logs() === $lg + 2, '… Wiederholung: kein weiterer Hinweis');
$ra(['rid' => 7001, 'cnt' => 1, 'done' => 1]); $step(); $ra(['rid' => 7001, 'cnt' => 1, 'done' => 0]);
t($done(7001) === 0 && $row(7001)['urgent'] === 1 && count($mails($AM)) === 2 && gwf_open_count(user_load($AM)) === $base + 1, 'done=0 ohne urg: wieder offen und dringend gezählt, ohne neuen Hinweis');
// erst erledigt eingetroffen, später wieder offen
$step(); $ra(['rid' => 7002, 'cnt' => 0, 'urg' => 1, 'done' => 1]); $m0 = count($mails($AM));
$step(); $ra(['rid' => 7002, 'cnt' => 1, 'urg' => 1, 'done' => 0]);
t($m0 === 2 && count($mails($AM)) === 3, 'schon erledigt eingetroffen: kein Hinweis; später offen + dringend: Hinweis');
$ra(['rid' => 7003, 'cnt' => 1]); $ra(['rid' => 7004, 'cnt' => 1, 'done' => 1]);
t(array_map(fn($r) => (int)$r['rid'], sozapi_adult_reports_list(user_load($AM))) === [7002, 7001, 7003, 7004], 'Liste: offene dringende, offene, dann erledigte');
// verspätet ausgeführte Aufrufe: der jüngste signierte Stand gilt, in beide Richtungen
$step(); $m0 = count($mails($AM)); $l0 = $logs();
$ra(['rid' => 7010, 'cnt' => 1, 'urg' => 1, 'done' => 0]); $ra(['rid' => 7010, 'cnt' => 1, 'urg' => 1, 'done' => 1], ['ts' => $NOW - 30]);
t($done(7010) === 0 && count($mails($AM)) === $m0 + 1, 'älteres done=1 nach neuerem done=0: bleibt offen und dringend');
$step(); $ra(['rid' => 7010, 'cnt' => 1, 'urg' => 1, 'done' => 1]); $ra(['rid' => 7010, 'cnt' => 1, 'urg' => 1, 'done' => 0], ['ts' => $NOW - 30]);
t($done(7010) === 1 && count($mails($AM)) === $m0 + 1 && $logs() === $l0 + 1, 'älteres done=0 nach neuerem done=1: bleibt erledigt, kein Hinweis');
$ra(['rid' => 7010, 'cnt' => 1, 'urg' => 1, 'done' => 0], ['ts' => $NOW + 1]);
t($done(7010) === 0 && $logs() === $l0 + 2, '… neueres done=0 öffnet wieder');
$ra(['rid' => 7011, 'cnt' => 1, 'done' => 0]); $ra(['rid' => 7011, 'cnt' => 1, 'urg' => 1, 'done' => 0], ['ts' => $NOW - 30]);
t($row(7011)['urgent'] === 1 && $row(7011)['urgent_ts'] === $NOW && $logs() === $l0 + 3, 'dringend geht auch verspätet nicht verloren und wird gemeldet');
// Aufräumen: offene dringende bleiben, andere fallen nach 400 Tagen weg
$db->exec('UPDATE sozapi_adult_reports SET last_ts = ' . ($NOW - 500 * 86400) . ' WHERE rid IN (7002, 7003, 7004)');
sozapi_adult_reports_prune($NOW);
t($row(7002) !== null && $row(7003) === null && $row(7004) === null && $row(7001) !== null, 'Aufräumen: offene dringende Meldung bleibt auch nach 400 Tagen');
// echt gleichzeitig: ein Hinweis, ein Protokolleintrag
unset($GLOBALS['__g18_now']); $db->exec('DELETE FROM gwf_notify'); $db->exec('DELETE FROM inbox_mail'); $l0 = $logs();
foreach ([0, 1] as $round) {   // 0 = neue Zeile, 1 = erledigt → wieder offen
    if ($round) { $db->exec('DELETE FROM gwf_notify'); $db->exec('UPDATE sozapi_adult_reports SET done = 1, state_ts = 0 WHERE rid = 7020'); }
    file_put_contents($script, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); $c = json_decode(' . var_export(json_encode($GLOBALS['__db_cfg'] ?? null), true) . ', true); if ($c) $GLOBALS["__db_cfg"] = $c;'
        . ' require ' . var_export(__DIR__ . '/../../inc/core/pages.php', true) . '; require ' . var_export(__DIR__ . '/../../inc/modules/sozapi.php', true) . '; site_db(); while (microtime(true) < ' . (microtime(true) + 1.5) . ') usleep(500); echo json_encode(sozapi_report_adult(["rid" => 7020, "cnt" => 1, "urg" => 1, "done" => 0], time()));');
    $procs = []; for ($i = 0; $i < 5; $i++) { $pp = null; $pr = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp); $procs[] = [$pr, $pp]; }
    $outs = []; foreach ($procs as [$pr, $pp]) { $outs[] = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); proc_close($pr); }
    t($outs === array_fill(0, 5, '{"ok":true}') && $logs() === $l0 + $round + 1 && count($mails($AM)) === $round + 1 && $done(7020) === 0, 'fünf gleichzeitige Aufrufe (' . ($round ? 'wieder offen' : 'neu') . '): genau ein Hinweis und ein Protokolleintrag (' . substr(implode(' | ', array_unique($outs)), 0, 200) . ')');
}

// ---------- Recht + OIDC ----------
t(isset(PERMISSIONS['social.access']) && isset(PERMISSIONS['federation.moderate']) && isset(PERMISSION_META['federation.moderate']) && isset(PERMISSION_CATEGORIES[PERMISSION_META['federation.moderate'][0]]) && isset(PERMISSION_META['social.access']), 'Rechte social.access + federation.moderate mit Kategorie und Emoji');
$app = oidc_ghostsozials_client('https://social.example.org/auth/oidc/callback');
t($app['created'] === true && str_starts_with($app['client_id'], 'gnc_') && str_starts_with($app['secret'], 'gns_') && setting('ghostsozials_oidc_client', '') === $app['client_id'], 'OIDC-App „ghostsozials“ angelegt (Geheimnis nur einmal, nur als Hash gespeichert)');
$row = oa_app_by_client($app['client_id']);
t($row['req_perm'] === 'social.access' && $row['redirects'] === ['https://social.example.org/auth/oidc/callback'] && (int)$row['user_id'] === 0 && $row['secret_hash'] === hash('sha256', $app['secret']) && !str_contains(json_encode($row), $app['secret']), 'App: Recht social.access, genau eine Weiterleitung, vertraulich, Hash');
$again = oidc_ghostsozials_client('https://social.example.org/auth/oidc/callback'); t($again['created'] === false && $again['secret'] === '' && $again['client_id'] === $app['client_id'], 'erneutes ensure: gleiche App, kein neues Geheimnis');
t(oidc_first_party($row) && oidc_is_ghostsozials($row) && mstdn_is_app($row), 'App zählt als eigene Dienst-App (SSO) und teilt die Altersfrage');
$thr = function (callable $f) { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } };
$chal = rtrim(strtr(base64_encode(hash('sha256', 'verifier', true)), '+/', '-_'), '=');
$goodQ = ['client_id' => $app['client_id'], 'redirect_uri' => 'https://social.example.org/auth/oidc/callback', 'response_type' => 'code', 'scope' => 'openid profile', 'state' => 'abcdefghijklmnop12345', 'nonce' => 'n-0S6_WzA2Mj',
          'code_challenge' => $chal, 'code_challenge_method' => 'S256'];
t($thr(fn() => oa_check_request($goodQ)) === '', 'authorize: vollständige Anfrage (PKCE S256 + state + nonce + exakte Weiterleitung) wird angenommen');
foreach (['code_challenge' => 'PKCE', 'state' => 'state', 'nonce' => 'nonce', 'redirect_uri' => 'redirect_uri', 'code_challenge_method' => 'PKCE'] as $drop => $why) {
    $q = $goodQ; unset($q[$drop]); $m = $thr(fn() => oa_check_request($q));
    t($m !== '' && stripos($m, $why) !== false, 'authorize: ohne ' . $drop . ' abgelehnt (' . $m . ')');
}
$q = $goodQ; $q['code_challenge_method'] = 'plain'; t($thr(fn() => oa_check_request($q)) !== '', 'authorize: PKCE „plain“ abgelehnt');
$q = $goodQ; $q['state'] = 'kurz'; t($thr(fn() => oa_check_request($q)) !== '', 'authorize: zu kurzer state abgelehnt');
$q = $goodQ; $q['redirect_uri'] = 'https://social.example.org/auth/oidc/callback/'; t($thr(fn() => oa_check_request($q)) !== '', 'authorize: Weiterleitung nicht exakt gleich (Schrägstrich) → abgelehnt');
$q = $goodQ; $q['redirect_uri'] = 'https://evil.example/auth/oidc/callback'; t($thr(fn() => oa_check_request($q)) !== '', 'authorize: fremde Weiterleitung abgelehnt');
$q = $goodQ; $q['redirect_uri'] = 'https://social.example.org/auth/oidc/callback?x=1'; t($thr(fn() => oa_check_request($q)) !== '', 'authorize: Weiterleitung mit Abfrage abgelehnt');
$q = $goodQ; $q['scope'] = 'openid profile read'; t($thr(fn() => oa_check_request($q)) !== '', 'authorize: keine API-Rechte über diese App (nur openid/profile/email)');
$q = $goodQ; $q['scope'] = 'profile'; t($thr(fn() => oa_check_request($q)) !== '', 'authorize: ohne openid abgelehnt');
$q = $goodQ; $q['response_type'] = 'token'; t($thr(fn() => oa_check_request($q)) !== '', 'authorize: Implicit-Fluss (response_type=token) abgelehnt');
[$a1, $sc, $red, $state, $ch, $oidc] = oa_check_request($goodQ);
t($sc === [] && $red === 'https://social.example.org/auth/oidc/callback' && $ch === $chal && ($oidc['n'] ?? '') === 'n-0S6_WzA2Mj', 'authorize: nur Identität (keine API-Rechte), Challenge + nonce übernommen');
// Token: Code ohne Challenge wird nie eingelöst
$code = oa_issue_code($a1, $A, [], $red, '', $oidc);
$m = $thr(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'client_id' => $app['client_id'], 'client_secret' => $app['secret']]));
t(stripos($m, 'PKCE') !== false, 'token: Code ohne Challenge → abgelehnt (' . $m . ')');
$code = oa_issue_code($a1, $A, [], $red, $chal, $oidc);
$m = $thr(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'client_id' => $app['client_id'], 'client_secret' => $app['secret'], 'code_verifier' => 'falsch-falsch-falsch-falsch-falsch-falsch-falsch']));
t($m !== '', 'token: falscher code_verifier abgelehnt');
$code = oa_issue_code($a1, $A, [], $red, $chal, $oidc);
$m = $thr(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $app['client_id'], 'client_secret' => $app['secret'], 'code_verifier' => 'verifier-verifier-verifier-verifier-verifier']));
t(stripos($m, 'redirect_uri') !== false, 'token: ohne redirect_uri abgelehnt (' . $m . ')');
$ver = str_repeat('v', 43); $chal2 = rtrim(strtr(base64_encode(hash('sha256', $ver, true)), '+/', '-_'), '=');
$code = oa_issue_code($a1, $A, [], $red, $chal2, $oidc);
$tok = oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'client_id' => $app['client_id'], 'client_secret' => $app['secret'], 'code_verifier' => $ver]);
t(!empty($tok['access_token']) && !empty($tok['id_token']), 'token: richtiger Ablauf (Code + Verifier + Geheimnis) liefert id_token');
$m = $thr(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'client_id' => $app['client_id'], 'client_secret' => $app['secret'], 'code_verifier' => $ver])); t($m !== '', 'token: Code nur einmal einlösbar');
$parts = explode('.', (string)$tok['id_token']); $claims = json_decode(base64_decode(strtr($parts[1], '-_', '+/')), true);
t(($claims['sub'] ?? '') === (string)$A && ($claims['aud'] ?? '') === $app['client_id'] && ($claims['nonce'] ?? '') === 'n-0S6_WzA2Mj' && ($claims['preferred_username'] ?? '') === 'sza' . $sfx, 'id_token: sub = GhostID-Nummer, aud, nonce, preferred_username');
t(oidc_user_allowed($row, user_load($A)) && !oidc_user_allowed($row, user_load($NA)) && !oidc_user_allowed($row, user_load($BAN)) && !oidc_user_allowed($row, user_load($INA)), 'Anmeldung: Recht social.access nötig; gebannt/deaktiviert nie');
$tool = (string)file_get_contents(__DIR__ . '/../../tools/ghostsozials-oidc.php'); t(str_contains($tool, '/auth/oidc/callback') && str_contains($tool, 'oidc_ghostsozials_client('), 'Root-Werkzeug tools/ghostsozials-oidc.php (ensure/remove) vorhanden');
t(oidc_ghostsozials_client_remove() === true && setting('ghostsozials_oidc_client', '') === '' && oa_app_by_client($app['client_id']) === null, 'App entfernen: widerruft alles');
t($thr(fn() => oidc_ghostsozials_client('http://social.example.org/auth/oidc/callback')) !== '' && $thr(fn() => oidc_ghostsozials_client('https://a.example/x https://b.example/y')) !== '', 'App-Weiterleitung: nur genau eine https-Adresse');

// ---------- GhostID der gemeldeten Person: nur, um ihr selbst den Eintrag nicht zu zeigen ----------
set_setting('discord_nsfw_off', ''); $db->exec('DELETE FROM sozapi_adult_reports'); $NOW += 3600; $GLOBALS['__g18_now'] = $NOW; $verify($AM);
$a = $ra(['rid' => 4800, 'cnt' => 1, 'urg' => 1, 'sub' => (string)$AM]); $b = $ra(['rid' => 4801, 'cnt' => 1]);
t($a['code'] === 200 && $b['code'] === 200 && (string)$one('SELECT target_sub FROM sozapi_adult_reports WHERE rid = 4800') === (string)$AM && (string)$one('SELECT target_sub FROM sozapi_adult_reports WHERE rid = 4801') === '', 'report.adult: sub wahlweise (alter Fork ohne Angabe: wie bisher)');
$ra(['rid' => 4800, 'cnt' => 2]);
t((string)$one('SELECT target_sub FROM sozapi_adult_reports WHERE rid = 4800') === (string)$AM, '… eine Wiederholung ohne sub lässt die Angabe stehen');
$um = user_load($AM);
t(array_column(sozapi_adult_reports_list($um), 'rid') == [4801] && !str_contains(sv_sozapi_adult_card($um), '#4800') && !str_contains(sv_sozapi_adult_card($um), 'DRINGEND') && !str_contains(admin_gwf_html($um), '#4800'), 'betroffene Person: eigener Eintrag fehlt in Liste, Karte und Tab');
t(sozapi_urgent_open($um) === 0 && sozapi_urgent_latest($um) === 0 && sozapi_urgent_open() === 1 && sozapi_urgent_latest() > 0, '… auch in der Anzahl und beim Hinweis');
t(sozapi_urgent_open(user_load($O)) === 1 && sozapi_own_subs(user_load($O)) === [], 'Besitzerin sieht alles');
file_put_contents(SV_SUPERUSERS_FILE, '');
t(($UG($A)['j']['root'] ?? null) === false && ($UG($O)['j']['root'] ?? null) === true, 'user.get: root nur für Besitzerin/RootAdmin');
t(($UG($A)['j']['ids'] ?? null) === [(string)$A], 'user.get: ids = die zusammengehörigen GhostIDs, nur Nummern');

echo "\n$n Prüfungen, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
