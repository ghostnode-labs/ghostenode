<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Konto-Schutz (inc/modules/kontoschutz.php): Reifezeit neuer Faktoren, Meldungen, „Das war ich nicht“, E-Mail-Fristen.
 * Kern: eine gekaperte Sitzung der Besitzerin scheitert oder ist mit einem Klick rückgängig. Nur Mocks (Test-Authenticator, Mail-Haken),
 * eingebauter PHP-Server auf 127.0.0.1.
 *   php tools/tests/kontoschutz_test.php        php tools/ci/my.php tools/tests/kontoschutz_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnks-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'ghostnode.test';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require $root . '/inc/modules/pwlink.php';
require $root . '/inc/modules/inbox.php';
require_once __DIR__ . '/_csrf.php';
ob_start();   // Ausgabe erst am Ende: auth_finish_login im Testprozess braucht noch keine gesendeten Kopfzeilen
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();
$fails = 0; $n = 0; $lastHttp = '';
function t(bool $ok, string $name): void { global $fails, $n, $lastHttp; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) { $fails++; if ($lastHttp !== '') echo "     (letzte HTTP-Antwort: $lastHttp)\n"; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$warns = [];
set_error_handler(function ($no, $str, $file, $line) use (&$warns) { if (!(error_reporting() & $no)) return true; $warns[] = "$str @ " . basename($file) . ":$line"; return true; });
require __DIR__ . '/_passkey.php';

$PW = 'Test-Passwort-123!';
acc_schema();
$roleU = (int)$db->query('SELECT id FROM roles WHERE is_system = 0 ORDER BY id LIMIT 1')->fetchColumn();
$ownName = 'ksown' . bin2hex(random_bytes(3));
$OWN = auth_create($ownName, $PW, 1, 'Besitzerin');
$db->prepare('UPDATE users SET email = ?, email_verified = 1 WHERE id = ?')->execute(['chefin@example.test', $OWN]);
$one = function (string $sql, array $a = []) use ($db) { $s = $db->prepare($sql); $s->execute($a); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$user = function (int $id) use ($db) { $s = $db->prepare('SELECT * FROM users WHERE id = ?'); $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC); $s->closeCursor(); return $r; };
$ripen = function (int $id) use ($db) { $db->exec('UPDATE users SET totp_ripe = 0, rec_ripe = 0, pw_ripe = 0 WHERE id = ' . $id); $db->exec('UPDATE webauthn_credentials SET ripe_at = 0 WHERE user_id = ' . $id); };
$calm = fn() => $db->exec('DELETE FROM login_attempts');

// ---------- Server ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$prep = '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__news_mail"] = function ($to, $s, $b, $h) { file_put_contents(' . var_export($tmp . '/mail.log', true) . ', json_encode([$to, $b]) . "\n", FILE_APPEND); return true; };'
    . ' $u = parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH);'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["webauthn.php", "admin.php", "konto-zurueck.php", "passwort-neu.php", "oauth.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;';
file_put_contents($tmp . '/router.php', $prep);
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$HO = 'http://localhost:' . $port;
set_setting('site_url', 'https://ghostnode.test');
// auch die Meldungen aus dem Testprozess selbst landen im Mail-Haken
$GLOBALS['__news_mail'] = function ($to, $s, $b, $h) use ($tmp) { file_put_contents($tmp . '/mail.log', json_encode([$to, $b]) . "\n", FILE_APPEND); return true; };
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true): array {
    global $port, $HO, $lastHttp;
    if ($csrf && !preg_grep('/^X-CSRF-Token:/i', $hdr)) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init($HO . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr, CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0) Firefox/130.0', CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1']]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($post) ? http_build_query($post) : $post]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $lastHttp = $path . ' → ' . $code . ' ' . mb_substr(urldecode(preg_replace('/\s+/', ' ', substr($r, 0, $hs) . ' ' . substr($r, $hs))), 0, 400);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$wa = fn(string $a, array $body, string $jar, array $extra = []) => req('/webauthn.php?a=' . $a, $jar, json_encode($body), array_merge(['Content-Type: application/json', 'Origin: ' . $HO], $extra));
$post = fn(string $jar, array $f) => req('/admin.php', $jar, ['tab' => 'account'] + $f, ['Origin: ' . $HO]);
$loc = fn(array $r) => urldecode((string)$r['head']);
$login = function (string $name, string $pw, string $jar) use ($HO) { @unlink($jar); return req('/admin.php', $jar, ['username' => $name, 'password' => $pw, 'login' => '1', 'next' => 'admin.php'], ['Origin: ' . $HO], false); };
$pkSecond = function (string $jar, TestAuth $a) use ($wa, $HO) {
    $r = $wa('login_options', ['mode' => 'second'], $jar);
    return $wa('login_finish', ['mode' => 'second', 'credential' => mkget($a, 'localhost', pk_b64u_dec($r['json']['options']['challenge'] ?? ''), $HO)], $jar);
};
$addKey = function (string $jar, string $confirm) use ($wa, $HO): array {
    $a = new TestAuth(-7);
    $r = $wa('reg_options', ['confirm' => $confirm], $jar);
    if (empty($r['json']['options'])) return [null, $r];
    return [$a, $wa('reg_finish', ['credential' => mkreg($a, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO, ['be' => true, 'transports' => ['internal']]), 'name' => 'Schluessel'], $jar)];
};
$localKey = function (int $uid) use ($HO, $port): TestAuth {
    $a = new TestAuth(-8); $_SERVER['HTTP_HOST'] = 'localhost:' . $port;
    $o = webauthn_reg_options(user_load($uid)); webauthn_reg_finish(user_load($uid), mkreg($a, 'localhost', pk_b64u_dec($o['challenge']), $HO), 'Echt');
    $_SERVER['HTTP_HOST'] = 'ghostnode.test';
    return $a;
};
$mails = function () use ($tmp): array {
    $out = [];
    foreach (@file($tmp . '/mail.log', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
        [$to, $body] = json_decode($l, true);
        preg_match('/Content-Type: text\/plain.*?\r\n\r\n(.*?)\r\n--/s', $body, $m);
        $out[] = ['to' => $to, 'text' => (string)base64_decode($m[1] ?? '')];
    }
    return $out;
};
$tokenIn = fn(string $text) => preg_match('/konto-zurueck\.php#t=([A-Za-z0-9_-]{43})/', $text, $m) ? $m[1] : '';
$tokens = function (string $to) use ($mails, $tokenIn): array { return array_values(array_filter(array_map(fn($m) => $m['to'] === $to ? $tokenIn($m['text']) : '', $mails()))); };
/** die Seite „Das war ich nicht“ wie im Browser: erst öffnen (Gast-Sitzung), dann der Knopf */
$undo = function (string $token, string $jar) use ($HO) {
    @unlink($jar);
    req('/konto-zurueck.php', $jar);
    return req('/konto-zurueck.php', $jar, ['t' => $token], ['Origin: ' . $HO]);
};
$clearMail = fn() => @unlink($tmp . '/mail.log');

try {
    // ================================================================ 1. Ersteinrichtung: niemand wird ausgesperrt
    $new = auth_create('ksneu' . bin2hex(random_bytes(3)), $PW, $roleU); $newName = (string)$user($new)['username'];
    $jn = $tmp . '/jn'; $login($newName, $PW, $jn);
    [$K1, $r] = $addKey($jn, $PW);
    t(count((array)($r['json']['codes'] ?? [])) === 8, 'Ersteinrichtung: erster Passkey mit Codes');
    t((int)$one('SELECT ripe_at FROM webauthn_credentials WHERE user_id = ?', [$new]) > time() + 86000 && (int)$user($new)['rec_ripe'] > time() + 86000, 'neuer Schlüssel und neue Codes: 24 h Reifezeit');
    $calm();
    $r = $post($jn, ['action' => 'totp_recovery', 'current' => $PW]);
    t(str_contains($r['head'], 'totp=codes'), 'Passwort (Bestand, reif) bestätigt sofort');
    // Konto ohne Passwort, nur der neue Schlüssel → er zählt, sonst wäre es ausgesperrt
    $db->exec('UPDATE users SET pw_set = 0 WHERE id = ' . $new);
    t(!ks_has_mature(user_load($new)), 'ohne Passwort und nur unreife Faktoren: kein reifer Nachweis');
    $_SESSION['pk_proof'] = null; webauthn_proof_add($new, 'passkey', false);
    t(webauthn_reauth_ok(user_load($new), '', true, true), '… dann zählt der neue Faktor (Ersteinrichtung)');

    // ================================================================ 2. Reifezeit
    $db->exec('UPDATE users SET pw_set = 1 WHERE id = ' . $new);
    $calm();
    $kid = (int)$one('SELECT id FROM webauthn_credentials WHERE user_id = ?', [$new]);
    $_SESSION['pk_proof'] = null; webauthn_proof_add($new, 'passkey', false);
    t(!webauthn_reauth_ok(user_load($new), '', true, true), 'unreifer Passkey bestätigt keine Entfernung (es gibt das reife Passwort)');
    $_SESSION['pk_proof'] = null; webauthn_proof_add($new, 'passkey', false);
    t(webauthn_reauth_ok(user_load($new), '', true, false), '… zum Hinzufügen weiterer Faktoren aber schon');
    $GLOBALS['__ks_now'] = time() + KS_RIPE + 60;
    $_SESSION['pk_proof'] = null; webauthn_proof_add($new, 'passkey', ks_ripe($one('SELECT ripe_at FROM webauthn_credentials WHERE id = ?', [$kid])));
    t(webauthn_reauth_ok(user_load($new), '', true, true), 'nach 24 h zählt er');
    unset($GLOBALS['__ks_now']);
    $sec = totp_new_secret(); totp_enable($new, $sec);
    $code = function () use ($sec, $new) { set_setting('totp_last_' . $new, '0'); return totp_code($sec, intdiv(time(), 30)); };
    t(!webauthn_reauth_ok(user_load($new), $code(), false, true), 'neue App: ihr Code bestätigt 24 h lang nichts Heikles');
    $ripen($new); $calm();
    t(webauthn_reauth_ok(user_load($new), $code(), false, true), '… gereift schon');
    t((int)$user($OWN)['pw_ripe'] === 0 && (int)$user($OWN)['totp_ripe'] === 0, 'Bestand gilt als reif (0)');

    // ================================================================ 3. Gekaperte Sitzung der Besitzerin
    $REAL = $localKey($OWN); $ripen($OWN);
    $realCred = pk_b64u($REAL->credId);
    $appSecret = totp_new_secret(); totp_enable($OWN, $appSecret); $ripen($OWN);
    $codes = recovery_issue($OWN); $ripen($OWN);
    $before = $user($OWN);
    $hij = $tmp . '/hij'; $login($ownName, $PW, $hij); $calm();
    $r = $pkSecond($hij, $REAL);
    t(!empty($r['json']['ok']) && !ks_open_cases($OWN), 'Besitzerin angemeldet (diese Sitzung wird „gekapert“)');
    $clearMail(); $calm();

    // ohne Passwort bzw. Faktor
    $r = $post($hij, ['action' => 'totp_begin']);
    t(str_contains($loc($r), 'schon eine Authenticator-App') && $user($OWN)['totp_secret'] === $before['totp_secret'], 'Angriff 1: App überschreiben scheitert');
    [, $r] = $addKey($hij, '');
    t($r['code'] === 403, 'Angriff 2: eigenen Passkey ohne Bestätigung hinzufügen scheitert');
    $calm();
    $rk = (int)$one('SELECT id FROM webauthn_credentials WHERE user_id = ?', [$OWN]);
    $r = $post($hij, ['action' => 'wa_delete', 'id' => $rk, 'confirm' => '']);
    t(webauthn_get($OWN, $rk) !== null, 'Angriff 3: echten Passkey ohne Bestätigung löschen scheitert');
    $calm();
    $r = $post($hij, ['action' => 'totp_recovery', 'current' => '']);
    t($user($OWN)['totp_recovery'] === $before['totp_recovery'], 'Angriff 4: neue Codes ohne Bestätigung scheitern');
    $calm();
    // E-Mail ändern geht ohne Abfrage (Hauptregel) – wird gemeldet und ist rückgängig
    $post($hij, ['action' => 'acc_email', 'email' => 'boese@example.test']);
    $u = $user($OWN);
    t($u['email'] === 'boese@example.test' && $u['email_old'] === 'chefin@example.test' && (int)$u['email_old_until'] > time() + 250000 && (int)$u['email_hold_until'] > time() + 86000,
        'Angriff 5: E-Mail ändern (Alltag ohne neue Abfrage) – alte bleibt 72 h, neue 24 h ohne Passwort-Links');
    $db->exec('UPDATE users SET email_verified = 1 WHERE id = ' . $OWN);
    t(pwl_channels(user_load($OWN)) === ['email_old' => 'chefin@example.test'], 'Passwort-Links gehen nur an die alte Adresse');
    $tk = $tokens('chefin@example.test');
    t(count($tk) === 1 && !$tokens('boese@example.test') && str_contains($mails()[0]['text'], 'E-Mail-Adresse geändert') && str_contains($mails()[0]['text'], 'Firefox / Windows') && !str_contains($mails()[0]['text'], $codes[0]),
        'Meldung mit Link an die alte Adresse (Art, Gerät, keine Codes)');
    t($one("SELECT token_hash FROM acc_changes WHERE user_id = ?", [$OWN]) === hash('sha256', $tk[0]) && !str_contains((string)$one('SELECT snapshot FROM acc_cases WHERE user_id = ?', [$OWN]), $before['password_hash']),
        'gespeichert nur Link-Hash; Vorher-Stand verschlüsselt');
    // jetzt kennt der Angreifer auch das Passwort
    $calm();
    [$EVIL, $r] = $addKey($hij, $PW);
    t($EVIL !== null && !empty($r['json']['ok']), 'mit Passwort: eigener Passkey wird angelegt (unreif, gemeldet)');
    $calm();
    $_SESSION['pk_proof'] = null;
    $r = $wa('stepup_options', [], $hij);
    $wa('stepup_finish', ['credential' => mkget($EVIL, 'localhost', pk_b64u_dec($r['json']['options']['challenge']), $HO)], $hij);
    $post($hij, ['action' => 'wa_delete', 'id' => $rk, 'confirm' => '', 'wa_ok' => '1']);
    t(webauthn_get($OWN, $rk) !== null, 'der eigene neue Passkey zählt nicht als Bestätigung, um den echten zu löschen');
    $calm();
    $post($hij, ['action' => 'wa_delete', 'id' => $rk, 'confirm' => $PW]);
    t(webauthn_get($OWN, $rk) === null, 'mit dem (reifen) Passwort lässt er sich löschen …');
    $calm();
    $post($hij, ['action' => 'totp_recovery', 'current' => $PW]);
    t($user($OWN)['totp_recovery'] !== $before['totp_recovery'], '… und neue Codes erzeugen');
    $calm();
    // der Angreifer kann Meldung und Vorher-Stand nicht loswerden
    $mailsIn = (int)$one("SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND subject = 'Änderung an deinem Konto'", [$OWN]);
    $lockedId = (int)$one("SELECT MIN(id) FROM inbox_mail WHERE user_id = ? AND locked_until > 0", [$OWN]);
    t($mailsIn >= 4 && !inbox_delete($OWN, $lockedId), 'Postfach-Meldung nicht löschbar');
    inbox_empty($OWN);
    t((int)$one("SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND locked_until > 0", [$OWN]) === $mailsIn, '… auch nicht über „Postfach leeren“');
    t(str_contains(req('/admin.php?tab=account', $hij)['body'], 'id="aenderungen"'), 'Mein Konto: Karte „Letzte Änderungen“');

    // Wettlauf: ein Klick und viele gleichzeitige
    $pagejar = $tmp . '/undo';
    req('/konto-zurueck.php', $pagejar);
    $r = req('/konto-zurueck.php?t=' . $tk[0], $pagejar);
    t($r['code'] === 200 && count(ks_open_cases($OWN)) === 1 && preg_match('/^Referrer-Policy: same-origin\r?$/mi', $r['head']) && str_contains($r['head'], 'no-store'), 'GET ändert nichts (no-store, Referrer-Policy)');
    $r = req('/konto-zurueck.php', $pagejar, ['t' => $tk[0]], ['Origin: ' . $HO], false);
    t($r['code'] === 403 && count(ks_open_cases($OWN)) === 1, 'ohne CSRF-Token: abgelehnt');
    $mh = curl_multi_init(); $hs = []; $jars = [];
    for ($i = 0; $i < 4; $i++) {
        $j = $tmp . '/race' . $i; req('/konto-zurueck.php', $j);
        $ch = curl_init($HO . '/konto-zurueck.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POST => true, CURLOPT_COOKIEFILE => $j, CURLOPT_COOKIEJAR => $j, CURLOPT_POSTFIELDS => http_build_query(['t' => $tk[0]]),
            CURLOPT_HTTPHEADER => array_merge(['Origin: ' . $HO], test_csrf_hdr($j)), CURLOPT_RESOLVE => ['localhost:' . $port . ':127.0.0.1']]);
        curl_multi_add_handle($mh, $ch); $hs[] = $ch;
    }
    do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.1); } while ($run);
    $done = 0; foreach ($hs as $h) { if (str_contains((string)curl_multi_getcontent($h), 'Konto zurückgestellt</h1>')) $done++; curl_multi_remove_handle($mh, $h); curl_close($h); }
    curl_multi_close($mh);
    t($done === 1, '4 gleichzeitige Klicks: genau einer stellt zurück (' . $done . ')');
    $u = $user($OWN);
    t($u['email'] === 'chefin@example.test' && $u['password_hash'] === $before['password_hash'] && $u['totp_secret'] === $before['totp_secret'] && $u['totp_recovery'] === $before['totp_recovery'] && (int)$u['email_old_until'] === 0,
        'zurückgestellt: E-Mail, Passwort, App, Codes wie vorher');
    $keys = webauthn_list($OWN);
    t(count($keys) === 1 && $keys[0]['cred_id'] === $realCred, 'echter Passkey wieder da, der des Angreifers entfernt');
    t((int)$one('SELECT COUNT(*) FROM user_sessions WHERE user_id = ?', [$OWN]) === 0 && !str_contains(req('/admin.php?tab=account', $hij)['body'], 'id="passkeys"'), 'alle Sitzungen beendet (auch die gekaperte)');
    t((string)$one('SELECT snapshot FROM acc_cases WHERE user_id = ?', [$OWN]) === '' && ks_token_uid($tk[0]) === 0 && !ks_open_cases($OWN), 'Link verbraucht, Vorher-Stand gelöscht');
    $r = $undo($tk[0], $pagejar);
    t(str_contains($r['body'], 'ungültig, abgelaufen'), 'zweiter Klick: ungültig');
    $calm();
    $jr = $tmp . '/real'; $login($ownName, $PW, $jr); $r = $pkSecond($jr, $REAL);
    t(!empty($r['json']['ok']), 'danach Anmeldung mit altem Passwort und echtem Passkey');

    // ================================================================ 4. Alltag der Besitzerin: keine neue Abfrage
    $calm(); $clearMail();
    $post($jr, ['action' => 'acc_email', 'email' => 'chefin2@example.test']);
    t($user($OWN)['email'] === 'chefin2@example.test', 'E-Mail ändern mit reifer Anmeldung: ohne Passwort');
    $post($jr, ['action' => 'account_save', 'display_name' => 'Chefin']);
    t(count($tokens('chefin@example.test')) === 1, 'Anzeigename ändern meldet nichts, E-Mail-Wechsel genau einmal');
    // nur mit unreifem Faktor angemeldet: keine Ausnahme
    $NK = $localKey($OWN);
    $ju = $tmp . '/unripe'; $login($ownName, $PW, $ju); $calm(); $pkSecond($ju, $NK);
    $post($ju, ['action' => 'acc_email', 'email' => 'x@example.test']);
    t($user($OWN)['email'] === 'chefin2@example.test', 'Anmeldung nur mit unreifem Faktor: E-Mail ändern braucht eine reife Bestätigung');
    $calm();
    $db->prepare('UPDATE users SET discord_id = ?, discord_name = ? WHERE id = ?')->execute(['123456789012345678', 'D', $OWN]);
    $post($ju, ['action' => 'acc_unlink']);
    t($user($OWN)['discord_id'] !== '', '… und Trennen ist gesperrt');
    $calm();
    $post($ju, ['action' => 'acc_email', 'email' => 'x@example.test', 'confirm' => $PW]);
    t($user($OWN)['email'] === 'x@example.test' && (int)$user($OWN)['email_hold_until'] === 0, '… mit Passwort geht es (bestätigt: neue Adresse sofort gültig)');

    // ================================================================ 5. Fristen
    $mk = auth_create('ksm' . bin2hex(random_bytes(3)), $PW, $roleU); $mn = (string)$user($mk)['username'];
    $db->prepare('UPDATE users SET email = ?, email_verified = 1 WHERE id = ?')->execute(['mia@example.test', $mk]);
    $jm = $tmp . '/jm'; $login($mn, $PW, $jm); $calm(); $clearMail();
    $post($jm, ['action' => 'acc_email', 'email' => 'mia2@example.test', 'confirm' => $PW]);
    $first = $tokens('mia@example.test')[0] ?? '';
    $GLOBALS['__ks_now'] = time() + 71 * 3600;
    t($first !== '' && ks_token_uid($first) === $mk, 'Link gilt 71 h danach noch');
    $GLOBALS['__ks_now'] = time() + KS_UNDO + 60;
    t(ks_token_uid($first) === 0 && !ks_open_cases($mk) && !ks_restore($mk, 'Test') && ks_events($mk) === [], 'nach 72 h: ungültig');
    ks_purge();
    t((int)$one('SELECT COUNT(*) FROM acc_cases WHERE user_id = ?', [$mk]) === 0 && (int)$one('SELECT COUNT(*) FROM acc_changes WHERE user_id = ?', [$mk]) === 0, '… und Vorher-Stand gelöscht');
    $db->prepare('UPDATE users SET email_old = ?, email_old_until = ?, email_old_verified = 1, email_hold_until = ? WHERE id = ?')->execute(['mia@example.test', time() + KS_UNDO, time() + KS_RIPE, $mk]);
    unset($GLOBALS['__ks_now']); $db->exec('UPDATE users SET email_verified = 1 WHERE id = ' . $mk);
    $GLOBALS['__ks_now'] = time() + KS_RIPE + 60;
    t(pwl_channels(user_load($mk)) === ['email' => 'mia2@example.test', 'email_old' => 'mia@example.test'], 'nach 24 h gehen Links auch an die neue Adresse');
    $GLOBALS['__ks_now'] = time() + KS_UNDO + 60;
    t(pwl_channels(user_load($mk)) === ['email' => 'mia2@example.test'], 'nach 72 h nur noch an die neue');
    unset($GLOBALS['__ks_now']);
    // mehrere Änderungen: zurück auf den Stand vor der ersten
    $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['a@example.test', $mk]);
    $calm(); $clearMail();
    $post($jm, ['action' => 'acc_email', 'email' => 'b@example.test', 'confirm' => $PW]);
    $post($jm, ['action' => 'acc_email', 'email' => 'c@example.test', 'confirm' => $PW]);
    $both = $tokens('a@example.test');
    t(count($both) === 2 && (int)$one("SELECT COUNT(*) FROM acc_cases WHERE user_id = ? AND state = 'open'", [$mk]) === 1, 'zwei Änderungen: ein Vorgang, zwei Links an die ursprüngliche Adresse');
    $calm();
    $r = $undo($both[1], $tmp . '/u2');
    t($user($mk)['email'] === 'a@example.test' && ks_token_uid($both[0]) === 0, 'der spätere Link stellt den Stand vor der ersten Änderung her; alle Links verbraucht');
    // Bremse
    $calm();
    for ($i = 0; $i < 12; $i++) $r = $undo(str_repeat('a', 43), $tmp . '/br');
    t($r['code'] === 429, 'Bremse je IP für ungültige Links');
    $calm();

    // ================================================================ 6. Passwort-Link, erstes Passwort, Ansicht als Rolle, Export, Löschen, Server
    $db->prepare('UPDATE users SET pw_set = 0 WHERE id = ?')->execute([$mk]);
    $_SESSION['auth'] = null;
    acc_set_first_password(user_load($mk), 'Erstes-Passwort-987!', 'Erstes-Passwort-987!');
    t((int)$user($mk)['pw_ripe'] > time() + 86000, 'erstes Passwort: 24 h Reifezeit');
    $calm(); $clearMail();
    $jm2 = $tmp . '/jm2'; $login($mn, 'Erstes-Passwort-987!', $jm2);
    $post($jm2, ['action' => 'account_save', 'display_name' => 'M', 'password' => 'Noch-Eins-987!', 'password2' => 'Noch-Eins-987!', 'current' => 'Erstes-Passwort-987!']);
    t(password_verify('Noch-Eins-987!', $user($mk)['password_hash']), 'ohne anderen reifen Nachweis darf das neue Passwort sich selbst ändern (kein Aussperren)');
    $calm();
    $jo = $tmp . '/jo'; $login($ownName, $PW, $jo); $calm(); $pkSecond($jo, $REAL);
    $post($jo, ['action' => 'preview_start', 'id' => $roleU]);
    $n0 = (int)$one('SELECT COUNT(*) FROM acc_changes WHERE user_id = ?', [$OWN]); $em = $user($OWN)['email'];
    $post($jo, ['action' => 'acc_email', 'email' => 'v@example.test']);
    t($user($OWN)['email'] === $em && (int)$one('SELECT COUNT(*) FROM acc_changes WHERE user_id = ?', [$OWN]) === $n0, '„Ansicht als Rolle“: nichts geändert, nichts erfasst');
    $post($jo, ['action' => 'preview_end']);
    $mailNow = $user($OWN)['email'];
    $post($jo, ['action' => 'acc_email', 'email' => 'neu@example.test']);
    require_once $root . '/inc/modules/me.php';
    $ex = me_export(user_load($OWN));
    t(isset($ex['account_changes'][0]['what']) && !str_contains(json_encode($ex), 'token_hash') && !str_contains(json_encode($ex), 'snapshot'), 'Export: offene Änderungen ohne Vorher-Stand und Link-Hashes');
    // Server-Rettung
    file_put_contents($tmp . '/cli.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; $argv = ["login.php", "wiederherstellen", ' . var_export($ownName, true) . ']; require ' . var_export($root . '/tools/login.php', true) . ';');
    $out = (string)shell_exec(PHP_BINARY . ' ' . escapeshellarg($tmp . '/cli.php') . ' 2>&1');
    t(str_contains($out, 'wieder auf dem Stand') && $user($OWN)['email'] === $mailNow && !ks_open_cases($OWN) && (int)$one('SELECT COUNT(*) FROM user_sessions WHERE user_id = ?', [$OWN]) === 0,
        '„ghostnode login wiederherstellen“ stellt zurück und meldet ab');
    require_once $root . '/inc/modules/konto_loeschen.php';
    $db->prepare("INSERT INTO acc_cases (user_id, created, expires, snapshot) VALUES (?, ?, ?, 'x')")->execute([$mk, time(), time() + 100]);
    konto_loeschen(user_load($mk));
    t((int)$one('SELECT COUNT(*) FROM acc_cases WHERE user_id = ?', [$mk]) === 0 && (int)$one('SELECT COUNT(*) FROM acc_changes WHERE user_id = ?', [$mk]) === 0, 'Konto löschen entfernt Vorgänge und Stände');
    // ================================================================ 7. Angriffsketten nach der Prüfung
    $db->exec('DELETE FROM acc_changes'); $db->exec('DELETE FROM acc_cases'); $calm(); $clearMail();
    set_setting('totp_last_' . $OWN, '0');
    $ripen($OWN);
    $db->prepare('UPDATE users SET email = ?, email_verified = 1, discord_id = ?, email_old = ?, email_old_until = 0 WHERE id = ?')->execute(['chefin@example.test', '', '', $OWN]);
    $secrets = function (array $tks) use ($db, $OWN): bool {   // taucht ein Link/Token irgendwo auf, wo die Sitzung lesen kann?
        $hay = json_encode($db->query('SELECT * FROM inbox_mail')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC))
             . json_encode(me_export(user_load($OWN)));
        foreach ($tks as $x) if (str_contains($hay, $x)) return true;
        return str_contains($hay, 'konto-zurueck.php');
    };
    // Link aus dem Postfach
    $jh = $tmp . '/h2'; $login($ownName, $PW, $jh); $calm(); $pkSecond($jh, $REAL);
    $post($jh, ['action' => 'acc_email', 'email' => 'x2@example.test']);
    $tk2 = $tokens('chefin@example.test');
    $box = (string)$one("SELECT body_text FROM inbox_mail WHERE user_id = ? AND subject = 'Änderung an deinem Konto' ORDER BY id DESC LIMIT 1", [$OWN]);
    t(count($tk2) === 1 && str_contains($box, 'ging an deine E-Mail-Adresse') && !$secrets($tk2), 'Postfach, Protokoll und Export enthalten weder Link noch Token');
    // Adresse bei GhostNode selbst
    $calm(); ks_close($OWN); $clearMail();
    $own = 'jemand@' . inbox_domain();
    $db->prepare('UPDATE users SET email = ?, email_old_until = 0 WHERE id = ?')->execute([$own, $OWN]);
    wa_create($OWN, 'geheimer-name', ['read']);
    t(ks_own_mailbox($own) && count($mails()) === 1 && $tokenIn($mails()[0]['text']) === '', 'Adresse im eigenen Postfach-System: Meldung ohne Link');
    // Zugänge: melden, ohne Inhalt, Zurückstellen entzieht sie
    require_once $root . '/inc/modules/webapi.php';
    ks_close($OWN); $db->exec('DELETE FROM api_keys'); $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['chefin@example.test', $OWN]); $clearMail();
    $key = wa_create($OWN, 'geheimer-name', ['read']);
    $m = $mails()[0]['text'] ?? '';
    $tkA = $tokenIn($m);
    t($tkA !== '' && str_contains($m, 'Zugang hinzugefügt: API-Schlüssel') && !str_contains($m, substr($key, 4, 12)) && !str_contains($m, 'geheimer-name') && (int)$one('SELECT COUNT(*) FROM api_keys WHERE user_id = ?', [$OWN]) === 1,
        'API-Schlüssel: gemeldet mit Link, ohne Inhalt');
    $calm(); $undo($tkA, $tmp . '/u3');
    t((int)$one('SELECT COUNT(*) FROM api_keys WHERE user_id = ?', [$OWN]) === 0, '… Zurückstellen entzieht ihn');
    require_once $root . '/inc/modules/mailprog.php';
    require_once $root . '/inc/modules/mcpconn.php';
    require_once $root . '/inc/modules/admindev.php';
    $clearMail(); $calm();
    set_setting('mail_domain', 'example.org'); set_setting('mailprog_on', '1');
    if (mp_enabled()) { mp_pw_create(user_load($OWN), 'Laptop'); t(str_contains($mails()[0]['text'] ?? '', 'App-Passwort') && !str_contains($mails()[0]['text'] ?? '', 'Laptop'), 'App-Passwort: gemeldet ohne Namen'); }
    else t(false, 'App-Passwort: Mail-Programme ließen sich im Test nicht einschalten');
    set_setting('mail_domain', ''); set_setting('mailprog_on', '0');
    $clearMail();
    mcc_issue_code(['client' => ['id' => 1, 'name' => 'GeheimerClient'], 'endpoint' => array_key_first(MCC_ENDPOINTS), 'resource' => 'r', 'scopes' => ['read'], 'redirect' => 'https://x.test', 'challenge' => 'c'], user_load($OWN));
    t(str_contains($mails()[0]['text'] ?? '', 'Claude-Konnektor') && !str_contains($mails()[0]['text'] ?? '', 'GeheimerClient'), 'Claude-Konnektor: gemeldet');
    $clearMail();
    $dev = adm_issue(null, $OWN, ['name' => 'GeheimesHandy', 'kind' => 'phone', 'scopes' => array_keys(ADM_SCOPES)]);
    t(str_contains($mails()[0]['text'] ?? '', 'Admin-App') && !str_contains($mails()[0]['text'] ?? '', $dev['shown']) && !str_contains($mails()[0]['text'] ?? '', 'GeheimesHandy'), 'Admin-App: gemeldet, ohne Kopplungscode');
    $calm(); $tkD = $tokens('chefin@example.test')[0] ?? ''; $undo($tkD, $tmp . '/u4');
    t((int)$one('SELECT COUNT(*) FROM admin_devices WHERE user_id = ? AND revoked = 0', [$OWN]) === 0, '… Zurückstellen sperrt das Gerät');

    // alter Link nach Server-Rettung bzw. Eingriff der Verwaltung
    $vic = auth_create('ksv' . bin2hex(random_bytes(3)), $PW, $roleU); $vn = (string)$user($vic)['username'];
    $db->prepare('UPDATE users SET email = ?, email_verified = 1 WHERE id = ?')->execute(['vic@example.test', $vic]);
    $cli = function (string $cmd, string $who) use ($tmp, $root) {
        file_put_contents($tmp . '/cli2.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; $argv = ["login.php", ' . var_export($cmd, true) . ', ' . var_export($who, true) . ']; require ' . var_export($root . '/tools/login.php', true) . ';');
        return (string)shell_exec(PHP_BINARY . ' ' . escapeshellarg($tmp . '/cli2.php') . ' 2>&1');
    };
    $jv = $tmp . '/jv'; $login($vn, $PW, $jv);
    $stale = function () use ($post, $jv, $PW, $tokens, $clearMail, $calm) { $clearMail(); $calm(); $post($jv, ['action' => 'acc_email', 'email' => 'weg' . bin2hex(random_bytes(3)) . '@example.test', 'confirm' => $PW]); return $tokens('vic@example.test')[0] ?? ''; };
    $reset = function () use ($db, $vic, $jv, $login, $vn, $PW, $calm) { ks_close($vic); $db->prepare('UPDATE users SET email = ?, email_old_until = 0 WHERE id = ?')->execute(['vic@example.test', $vic]); $calm(); $login($vn, $PW, $jv); };
    foreach (['passwort', '2fa-aus'] as $cmd) {
        $old = $stale(); $cli($cmd, $vn);
        t($old !== '' && ks_token_uid($old) === 0 && !ks_restore($vic, 'Test') && (string)$one('SELECT snapshot FROM acc_cases WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$vic]) === '', 'alter Link nach „ghostnode login ' . $cmd . '“ wirkungslos');
        $db->prepare("UPDATE users SET password_hash = ?, must_change_pw = 0, pw_set = 1 WHERE id = ?")->execute([password_hash($PW, PASSWORD_DEFAULT), $vic]);
        $reset();
    }
    $adm = $tmp . '/adm'; $calm(); $login($ownName, $PW, $adm); $calm(); $pkSecond($adm, $REAL);
    foreach (['user_save', 'user_2fa_reset'] as $how) {
        $old = $stale(); $calm();
        req('/admin.php', $adm, ['tab' => 'users', 'action' => $how, 'id' => $vic, 'username' => $vn, 'role_id' => $roleU, 'active' => '1', 'password' => 'Vom-Admin-987!'], ['Origin: ' . $HO]);
        t($old !== '' && ks_token_uid($old) === 0 && !ks_restore($vic, 'Test'), 'alter Link nach ' . $how . ' durch die Verwaltung wirkungslos');
        $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $vic]);
        $reset();
    }

    // Umbenennen und Ablaufdatum
    $ripen($OWN); $calm(); $clearMail();
    req('/admin.php', $adm, ['tab' => 'users', 'action' => 'user_save', 'id' => $OWN, 'username' => 'gekapert' . substr($ownName, -6), 'active' => '1', 'expires_at' => '2027-01-01'], ['Origin: ' . $HO]);
    $tkN = $tokens('chefin@example.test')[0] ?? '';
    t($user($OWN)['username'] !== $ownName && $tkN !== '' && str_contains($mails()[0]['text'], 'Benutzername geändert') && str_contains($mails()[0]['text'], 'Ablaufdatum'), 'Umbenennen und Ablaufdatum werden gemeldet');
    $calm(); $undo($tkN, $tmp . '/u5');
    t($user($OWN)['username'] === $ownName && (string)$user($OWN)['expires_at'] === '', '… und zurückgestellt');
    // Name inzwischen vergeben
    $calm(); $login($vn, $PW, $jv); $st0 = ks_state($vic);
    $db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['neu' . $vn, $vic]); ks_record($vic, $st0);
    $squat = auth_create($vn, $PW, $roleU);
    $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['anders@example.test', $vic]);
    $note = ''; $clearMail();
    t(ks_restore($vic, 'Test', $note) && str_contains($note, 'vergeben') && $user($vic)['username'] === 'neu' . $vn && $user($vic)['email'] === 'vic@example.test', 'Name belegt: Rest zurückgestellt, ehrlich gemeldet');
    $tos = array_column($mails(), 'to');
    t(in_array('vic@example.test', $tos, true) && in_array('anders@example.test', $tos, true), '„Konto zurückgestellt“ auch an die Adresse von unmittelbar davor');

    // selbst gesetztes Passwort löscht keinen Passkey
    $calm(); $ripen($OWN); ks_close($OWN);
    $adm = $tmp . '/adm2'; $login($ownName, $PW, $adm); $calm(); $pkSecond($adm, $REAL);
    req('/admin.php', $adm, ['tab' => 'users', 'action' => 'user_save', 'id' => $OWN, 'username' => $ownName, 'active' => '1', 'password' => 'Gekapert-Passwort-9!'], ['Origin: ' . $HO]);
    t(password_verify('Gekapert-Passwort-9!', $user($OWN)['password_hash']) && (int)$user($OWN)['pw_ripe'] > time() + 86000, 'eigenes Passwort über die Benutzerverwaltung: 24 h Reifezeit');
    $rk2 = (int)$one('SELECT id FROM webauthn_credentials WHERE user_id = ? ORDER BY id LIMIT 1', [$OWN]); $nk = webauthn_count($OWN);
    $calm(); $post($adm, ['action' => 'wa_delete', 'id' => $rk2, 'confirm' => 'Gekapert-Passwort-9!']);
    t(webauthn_count($OWN) === $nk, '… und bestätigt damit kein Löschen eines Passkeys');
    $db->prepare('UPDATE users SET password_hash = ?, pw_ripe = 0 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $OWN]);

    // mehr als 20 Änderungen, Verlängerung, Deckel 14 Tage, Ablauf
    $calm(); ks_close($vic); $db->exec('DELETE FROM acc_changes WHERE user_id = ' . $vic); $clearMail();
    $chg = function (string $mail) use ($db, $vic) { $b = ks_state($vic); $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute([$mail, $vic]); ks_record($vic, $b); };
    $t0 = time();
    $GLOBALS['__ks_now'] = $t0;
    for ($i = 1; $i <= 25; $i++) $chg("m$i@example.test");
    $toOrig = count(array_filter($mails(), fn($m) => $m['to'] === 'vic@example.test'));
    t($toOrig === KS_MAILS_MAX && (int)$one('SELECT COUNT(*) FROM acc_changes WHERE user_id = ?', [$vic]) === 25, 'mehr als 20 Änderungen in 24 h: ' . $toOrig . ' Meldungen, alle erfasst');
    $firstTok = $tokens('vic@example.test')[0];
    $GLOBALS['__ks_now'] = $t0 + 86400 + 60; $clearMail();
    $chg('spaeter@example.test');
    t(count(array_filter($mails(), fn($m) => $m['to'] === 'vic@example.test')) === 1, 'nach 24 h wird wieder gemeldet');
    $GLOBALS['__ks_now'] = $t0 + KS_UNDO + 3600;
    t(ks_token_uid($firstTok) === $vic, 'Verlängerung: der erste Link gilt nach mehr als 72 h noch');
    for ($d = 3; $d <= 16; $d += 2) { $GLOBALS['__ks_now'] = $t0 + $d * 86400; $chg("d$d@example.test"); }
    t((int)$one("SELECT COUNT(*) FROM acc_cases WHERE user_id = ? AND state = 'open' AND expires - created > ?", [$vic, KS_MAX_AGE]) === 0, 'kein Vorher-Stand lebt länger als 14 Tage');
    $GLOBALS['__ks_now'] = $t0 + KS_MAX_AGE + 60;
    ks_purge();
    t(ks_token_uid($firstTok) === 0, 'nach 14 Tagen ist der erste Stand gelöscht');
    $GLOBALS['__ks_now'] = $t0 + 30 * 86400;
    ks_purge();
    t((int)$one('SELECT COUNT(*) FROM acc_cases WHERE user_id = ?', [$vic]) === 0 && (string)$user($vic)['email_old'] === '', 'Ablauf: Stände weg, bisherige E-Mail-Adresse geleert');
    unset($GLOBALS['__ks_now']);

    // Kontingent je Art: viele harmlose Änderungen machen eine wichtige nicht still; Postfach bekommt immer alles
    $calm(); ks_close($vic); $db->exec('DELETE FROM acc_changes WHERE user_id = ' . $vic); $db->exec('DELETE FROM inbox_mail WHERE user_id = ' . $vic); $clearMail();
    $db->prepare('UPDATE users SET email = ?, email_old_until = 0 WHERE id = ?')->execute(['vic@example.test', $vic]);
    for ($i = 0; $i < 25; $i++) ks_access($vic, 'access_api');
    $zug = array_values(array_filter($mails(), fn($m) => $m['to'] === 'vic@example.test'));
    t(count($zug) === KS_MAILS_MAX && str_contains($zug[KS_MAILS_MAX - 1]['text'], 'bitte prüfe dein Konto') && $tokenIn($zug[KS_MAILS_MAX - 1]['text']) !== '' && ks_token_uid($tokenIn($zug[KS_MAILS_MAX - 1]['text'])) === $vic
        && !str_contains($zug[0]['text'], 'bitte prüfe dein Konto'), 'Grenze je Art: 20 E-Mails, die letzte mit Hinweis und gültigem Link');
    $rows = fn() => $db->query("SELECT subject, read_at, trashed_at FROM inbox_mail WHERE user_id = " . $vic . " AND message_id = 'ks-access_api'")->fetchAll(PDO::FETCH_ASSOC);
    t(count($rows()) === 1 && str_contains($rows()[0]['subject'], '(25×)'), 'Postfach: gleichartige Meldungen hochgezählt, keine geht still unter (' . ($rows()[0]['subject'] ?? '') . ')');
    $db->exec("UPDATE inbox_mail SET read_at = 1, trashed_at = 1 WHERE user_id = " . $vic);
    ks_access($vic, 'access_api');
    t($rows()[0]['read_at'] === null && $rows()[0]['trashed_at'] === null && str_contains($rows()[0]['subject'], '(26×)'), '… und kommt wieder ungelesen in den Posteingang');
    $clearMail();
    $b = ks_state($vic); $db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['fremd@example.test', $vic]); ks_record($vic, $b);
    t(($tokens('vic@example.test')[0] ?? '') !== '' && (int)$one("SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND message_id = 'ks-email'", [$vic]) === 1,
        '20 harmlose Änderungen, dann E-Mail-Wechsel: E-Mail mit Link und Postfach-Meldung');
    // zweite Mail-Domain (GhostMail-Auswahl) bzw. schon vergebenes Postfach: kein Link
    require_once $root . '/inc/modules/mailreg.php'; mrg_db();
    $db->exec("INSERT INTO mailreg_requests (user_id, lpart, dom, address, status, mc_state, created, updated) VALUES (999999, 'x', 'spukpost.test', 'x@spukpost.test', 'aktiv', 1, 1, 1)");
    $db->exec("CREATE TABLE IF NOT EXISTS mailcow_box (user_id INTEGER PRIMARY KEY, address TEXT NOT NULL DEFAULT '', state INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->prepare('INSERT INTO mailcow_box (user_id, address) VALUES (?, ?)')->execute([999999, 'alt@altedomain.test']);
    foreach (['vic@spukpost.test' => 'zweite Mail-Domain', 'vic@altedomain.test' => 'Domain eines vergebenen Postfachs'] as $addr => $what) {
        ks_close($vic); $db->exec('DELETE FROM acc_changes WHERE user_id = ' . $vic); $db->prepare('UPDATE users SET email = ?, email_old_until = 0 WHERE id = ?')->execute([$addr, $vic]);
        $clearMail(); ks_access($vic, 'access_api');
        t(count($mails()) === 1 && $mails()[0]['to'] === $addr && $tokenIn($mails()[0]['text']) === '', $what . ': Meldung ohne Link');
    }
    $db->exec('DELETE FROM mailreg_requests WHERE user_id = 999999'); $db->exec('DELETE FROM mailcow_box WHERE user_id = 999999');
    t(!ks_own_mailbox('vic@example.test'), 'externe Adresse bleibt extern');

    // frisch verknüpftes Telegram zählt nicht als Bestätigung
    $db->prepare('INSERT INTO tg_links (tg_id, user_id, username, name, linked) VALUES (?, ?, ?, ?, ?)')->execute(['777001', $vic, 'x', 'X', time()]);
    $_SESSION['auth'] = null; unset($_SESSION['auth_pending']);
    auth_finish_login(user_load($vic), false, 'Telegram', ['telegram']);
    t(empty($_SESSION['auth']['ext_at']) && ks_session_unripe() && !twofa_external_fresh(user_load($vic)), 'neue Telegram-Verknüpfung: meldet an, bestätigt 24 h nichts');
    $db->exec('UPDATE users SET pw_set = 0 WHERE id = ' . $vic);
    auth_finish_login(user_load($vic), false, 'Telegram', ['telegram']);
    t(!empty($_SESSION['auth']['ext_at']), '… ohne anderen reifen Nachweis zählt sie (kein Aussperren)');
    $db->exec('UPDATE users SET pw_set = 1 WHERE id = ' . $vic);
    $db->exec('UPDATE tg_links SET linked = ' . (time() - KS_RIPE - 60) . ' WHERE user_id = ' . $vic);
    auth_finish_login(user_load($vic), false, 'Telegram', ['telegram']);
    t(!empty($_SESSION['auth']['ext_at']) && !ks_session_unripe(), '… nach 24 h wie bisher');

    // ================================================================ 8. Letzte Runde
    // ---- „Ansicht als Rolle“: Benutzerverwaltung am eigenen Konto geht nicht, Eingriffe an fremden werden gemeldet, Rettung geht
    $db->exec('DELETE FROM acc_changes'); $db->exec('DELETE FROM acc_cases'); $calm(); $clearMail(); $ripen($OWN);
    $db->prepare('UPDATE users SET username = ?, password_hash = ?, pw_set = 1, email = ?, email_verified = 1, email_old_until = 0 WHERE id = ?')->execute([$ownName, password_hash($PW, PASSWORD_DEFAULT), 'chefin@example.test', $OWN]);
    $jp = $tmp . '/jp'; $login($ownName, $PW, $jp); $calm(); $pkSecond($jp, $REAL);
    $post($jp, ['action' => 'acc_email', 'email' => 'dieb@example.test', 'confirm' => $PW]);
    $tkP = $tokens('chefin@example.test')[0] ?? '';
    $post($jp, ['action' => 'preview_start', 'id' => 1]);
    $b4 = $user($OWN); $k4 = webauthn_count($OWN);
    foreach (['user_save' => ['id' => $OWN, 'username' => 'uebernahme' . substr($ownName, -5), 'active' => '1', 'password' => 'Fremd-Passwort-99!'],
              'user_2fa_reset' => ['id' => $OWN], 'user_bulk' => ['ids' => [$OWN], 'op' => 'logout'], 'user_delete' => ['id' => $OWN]] as $a => $f) {
        $r = req('/admin.php', $jp, ['tab' => 'users', 'action' => $a] + $f, ['Origin: ' . $HO]);
        t($r['code'] === 403 && $user($OWN) == $b4 && webauthn_count($OWN) === $k4, 'Vorschau: ' . $a . ' auf das eigene Konto abgelehnt');
    }
    $_SESSION['auth']['uid'] = $OWN;
    t(!vo_allowed('admin.php', '', ['action' => 'user_bulk', 'ids' => ['5', (string)$OWN]]) && !vo_allowed('admin.php', '', ['action' => 'user_save', 'id' => (string)$OWN])
        && vo_allowed('admin.php', '', ['action' => 'user_save', 'id' => '999999']) && vo_page('/konto-zurueck.php') === '' && vo_page('/passwort-neu.php') === '', 'Sperre in viewonly.php; Rettungsseiten ausgenommen');
    $_SESSION['auth'] = null;
    $vp = auth_create('ksp' . bin2hex(random_bytes(3)), $PW, $roleU);
    totp_enable($vp, totp_new_secret());
    $r = req('/admin.php', $jp, ['tab' => 'users', 'action' => 'user_2fa_reset', 'id' => $vp], ['Origin: ' . $HO]);
    t((string)$user($vp)['totp_secret'] !== '' && str_contains(urldecode($loc($r)), 'Ansicht als Rolle'), 'Vorschau: Eingriffe an fremden Konten weist schon die Rangfolge ab');
    $calm(); req('/konto-zurueck.php', $jp);
    req('/konto-zurueck.php', $jp, ['t' => $tkP], ['Origin: ' . $HO]);
    t($tkP !== '' && $user($OWN)['email'] === 'chefin@example.test' && !ks_open_cases($OWN), '„Das war ich nicht“ geht im selben Browser trotz Vorschau');

    // ---- Rettung durch Server bzw. Verwaltung entzieht, was seit der Änderung dazukam
    $db->exec('DELETE FROM acc_changes'); $db->exec('DELETE FROM acc_cases'); $calm(); $clearMail();
    $vr = auth_create($rn = 'ksr' . bin2hex(random_bytes(3)), $PW, $roleU);
    $db->prepare('UPDATE users SET email = ?, email_verified = 1 WHERE id = ?')->execute(['r@example.test', $vr]);
    $keys = fn() => (int)$one('SELECT COUNT(*) FROM api_keys WHERE user_id = ?', [$vr]);
    $taken = function () use ($db, $vr) { wa_create($vr, 'dieb', ['read']); };
    foreach (['passwort', '2fa-aus'] as $cmd) {
        $taken(); $out = $cli($cmd, $rn);
        t($keys() === 0 && str_contains($out, 'Entzogen:') && !ks_open_cases($vr), 'ghostnode login ' . $cmd . ': Zugänge seit der Änderung entzogen und genannt');
    }
    wa_create($vr, 'alt', ['read']); ks_close($vr);
    $out = $cli('passwort', $rn);
    t($keys() === 1 && !str_contains($out, 'Entzogen:'), 'ohne offenen Vorgang bleibt alles');
    $db->exec('DELETE FROM api_keys'); $calm();
    $adm = $tmp . '/adm3'; $ripen($OWN); ks_close($OWN);
    $db->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $OWN]);
    $login($ownName, $PW, $adm); $calm(); $pkSecond($adm, $REAL);
    $save = fn(array $f) => req('/admin.php', $adm, ['tab' => 'users', 'id' => $vr, 'username' => $rn, 'role_id' => $roleU, 'active' => '1'] + $f, ['Origin: ' . $HO]);
    $taken(); $save(['action' => 'user_save', 'expires_at' => '2030-01-01']);
    t($keys() === 1 && !ks_open_cases($vr), 'Verwaltung ändert nur das Ablaufdatum: nichts entzogen');
    foreach (['user_save' => ['password' => 'Vom-Admin-987!'], 'user_2fa_reset' => []] as $a => $f) {
        $db->exec('DELETE FROM api_keys'); $taken();
        $r = $save(['action' => $a] + $f);
        t($keys() === 0 && str_contains($loc($r) . $r['body'], 'Entzogen:'), $a . ' durch die Verwaltung: Zugänge entzogen und genannt');
    }
    $taken(); $db->exec('DELETE FROM api_keys'); $taken();
    $save(['action' => 'user_save', 'password' => 'kurz']);
    t($keys() === 1 && ks_open_cases($vr), 'abgelehntes Passwort: nichts entzogen, Vorgang bleibt');
    // scheitert ein Teil (Datenbank gestört), wird er genannt statt „alles entzogen“ zu behaupten – der Rest läuft weiter
    $db->exec(stripos($engine, 'sqlite') !== false ? "CREATE TRIGGER ks_t_bad BEFORE DELETE ON api_keys BEGIN SELECT RAISE(ABORT, 'gestoert'); END"
        : "CREATE TRIGGER ks_t_bad BEFORE DELETE ON api_keys FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'gestoert'");
    $log0 = ini_set('error_log', $tmp . '/ks_bad.log');
    try { $txt = ks_rescue($vr); } finally { $db->exec('DROP TRIGGER ks_t_bad'); ini_set('error_log', (string)$log0); }
    t($keys() === 1 && str_contains($txt, 'AUSSER: API-Schlüssel ließen sich gerade nicht entziehen') && !str_contains($txt, 'Admin-App ließen'), 'gescheiterter Entzug wird genannt: ' . $txt);
    $txt = ks_rescue($vr);
    t($keys() === 0 && $txt !== '' && !str_contains($txt, 'AUSSER'), 'danach sauber entzogen, kein Vorbehalt');

    // ---- Verbundene App: melden und entziehen
    require_once $root . '/inc/modules/oidc.php';
    ks_close($vr); $db->exec('DELETE FROM api_keys'); $db->exec('DELETE FROM acc_changes WHERE user_id = ' . $vr); $clearMail(); $calm();
    $db->prepare('UPDATE users SET password_hash = ?, must_change_pw = 0, email = ? WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), 'r@example.test', $vr]);
    [$fremd] = oa_app_create($OWN, 'Fremde App', 'https://fremd.example/cb', true);
    $jr = $tmp . '/jr'; $login($rn, $PW, $jr);
    $consent = function (string $scope) use ($jr, $fremd, $HO) {
        $q = '/oauth.php?' . http_build_query(['r' => 'authorize', 'response_type' => 'code', 'client_id' => $fremd['client_id'], 'redirect_uri' => 'https://fremd.example/cb', 'scope' => $scope, 'state' => 's']);
        $g = req($q, $jr);
        preg_match('/name="nonce" value="([0-9a-f]+)"/', $g['body'], $m);
        return req($q, $jr, ['nonce' => $m[1] ?? '', 'do' => 'allow'], ['Origin: ' . $HO]);
    };
    $r = $consent('read');
    $tkO = $tokens('r@example.test')[0] ?? '';
    t(str_contains($r['head'], 'code=') && $tkO !== '' && str_contains($mails()[0]['text'], 'Verbundene App'), 'fremde App mit Rechten: Zustimmung wird gemeldet');
    preg_match('/[?&]code=([0-9a-f]+)/', $r['head'], $cm);
    $calm(); $undo($tkO, $tmp . '/u6');
    t((int)$one('SELECT COUNT(*) FROM oauth_codes WHERE user_id = ?', [$vr]) === 0 && (int)$one('SELECT COUNT(*) FROM oauth_grants WHERE user_id = ?', [$vr]) === 0, '… Zurückstellen entzieht Code und Zugang');
    [$mine] = [oidc_pelican_client('https://panel.example.test/auth/oauth/callback/ghostnode')];
    t(oidc_first_party(oa_app_by_client($mine['client_id'])), 'eigene Dienst-App gilt als eigene (bleibt still)');

    // ---- Domains nur aus der Server-Konfiguration und vergebenen Postfächern
    set_setting('mailreg_domains', 'example.test,spukpost.test');
    t(!ks_own_mailbox('opfer@example.test'), 'Einstellung aus der Verwaltung schaltet den Link nicht ab');
    require_once $root . '/inc/modules/mailreg.php'; mrg_db();
    $db->exec("INSERT INTO mailreg_requests (user_id, lpart, dom, address, status, mc_state, created, updated) VALUES (999999, 'x', 'angelegt.test', 'x@angelegt.test', 'aktiv', 1, 1, 1)");
    t(ks_own_mailbox('x@angelegt.test'), 'angelegtes GhostMail-Postfach: Domain zählt');
    $db->exec('DELETE FROM mailreg_requests WHERE user_id = 999999'); set_setting('mailreg_domains', '');

    // ---- reine Meldungen werden nach 72 h gelöscht
    $db->exec('DELETE FROM acc_changes');
    $db->prepare('INSERT INTO acc_changes (case_id, user_id, kind, created, device) VALUES (0, ?, ?, ?, ?), (0, ?, ?, ?, ?)')->execute([$vr, 'name', time() - KS_UNDO - 5, 'x', $vr, 'name', time() - 100, 'x']);
    ks_purge();
    t((int)$one('SELECT COUNT(*) FROM acc_changes') === 1, 'Meldungen ohne Vorgang: nach 72 h gelöscht');

    // ---- eigenes Kontingent, ehrlicher Postfachtext, Hinweis für die Besitzerin
    $db->exec('DELETE FROM acc_changes'); $db->exec('DELETE FROM inbox_mail'); $clearMail();
    for ($i = 0; $i < 25; $i++) ks_access($vr, 'access_api');
    $clearMail(); ks_access($vr, 'access_admin'); ks_access($vr, 'access_mcp');
    t(count($mails()) === 2, 'Admin-App und Konnektor haben ein eigenes E-Mail-Kontingent');
    $db->exec('DELETE FROM inbox_mail'); $db->exec('DELETE FROM acc_changes');
    $box = fn(int $u) => (string)$one('SELECT body_text FROM inbox_mail WHERE user_id = ? ORDER BY id DESC LIMIT 1', [$u]);
    $GLOBALS['__ks_mail'] = fn() => false; ks_access($vr, 'access_api'); unset($GLOBALS['__ks_mail']);
    t(!str_contains($box($vr), 'ging an deine E-Mail') && str_contains($box($vr), 'Ein Admin kann helfen') && !str_contains($box($vr), 'ghostnode login'), 'Versand scheitert: kein „Link ging raus“');
    ks_access($OWN, 'access_api');
    t(str_contains($box($OWN), 'ghostnode login wiederherstellen ' . $ownName), 'Besitzerin: Hinweis auf den Server-Weg');

    // ---- Zurückstellen vererbt nie einen RootAdmin-Namen
    $db->exec('DELETE FROM acc_changes'); $db->exec('DELETE FROM acc_cases');
    $rename = function (string $to) use ($db, $vr) { $b = ks_state($vr); $db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute([$to, $vr]); ks_record($vr, $b); };
    $rename($rn . 'neu'); file_put_contents(SV_SUPERUSERS_FILE, $rn . "\n");
    $note = '';
    t(ks_restore($vr, 'Test', $note) && $user($vr)['username'] === $rn . 'neu' && $note !== '', 'Name kam erst danach auf die RootAdmin-Liste: bleibt beim neuen Namen');
    file_put_contents(SV_SUPERUSERS_FILE, $rn . "neu\n");
    $rename($rn . 'x');
    t(ks_restore($vr, 'Test', $note) && $user($vr)['username'] === $rn . 'neu', 'eigener RootAdmin-Name wird zurückgegeben');
    unlink(SV_SUPERUSERS_FILE);

} finally {
    proc_terminate($proc);
}
$srvlog = (string)@file_get_contents($tmp . '/srv.log');
$lastHttp = '';
t(!preg_match('/PHP (Warning|Notice|Fatal|Deprecated)|kontoschutz[: ]/', $srvlog), 'Server-Protokoll sauber' . (preg_match('/(PHP (Warning|Notice|Fatal|Deprecated)|kontoschutz)[^\n]*/', $srvlog, $mm) ? ': ' . $mm[0] : ''));
t($warns === [], 'keine PHP-Warnungen' . ($warns ? ': ' . implode('; ', array_slice($warns, 0, 3)) : ''));
exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($n - $fails) . "/$n ok ($engine)\n";
exit($fails ? 1 : 0);
