<?php
/**
 * Tests für die Lizenz-Verwaltung auf der Webseite (9.0, Admin → 🔑 Lizenzen & Tags) – nur Testdaten und ein fester TEST-Server-Schlüssel.
 *   php tools/tests/nexuslic_admin_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/nexuslic_admin_test.php     (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Geprüft: Migration 3, ohne Server-Schlüssel kein Ausstellen (Liste/Sperren gehen), Ausstellen/Prüfen (nw_auth, a=mine), fester Kreuztest
 * mit der App (gleicher Schlüssel wie in apps/vrc-nexus/tests), Verlängern, Tags ändern (je Schlüssel / je Person), Sperren, nie „mod“/Besitzer,
 * Abgleich überschreibt Web-Schlüssel nicht, CSV ohne Formel-Einschleusung, Tags = Liste der App, Farben mit Kontrast ≥ 4,5:1,
 * Rechte (ohne licenses.manage 403), Schutz gegen fremde Herkunft. NIE gegen die echte Datenbank laufen lassen, nie den echten Server-Schlüssel.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlica-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;

// fester TEST-Server-Schlüssel (nur für Tests!) – derselbe Seed steht im App-Test (Kreuztest der Unterschrift)
const T_SEED_B64 = 'HLUz79JbDs9fnjbkvGd/Rffw4zO0Wuuf+N3IA1qNcco=';   // = sha256("vrc-nexus-test-server-key-do-not-use")
const T_PUB = 'MCowBQYDK2VwAyEA1vBTrGia5cJ3cr3kdXs5E6NZsTWyl4hyj24hZy71Vk4=';
const T_FIXTURE = 'NXK1.eyJ2IjoxLCJpZCI6IndlYjAwMDAwMDAwMSIsInVpZCI6InVzcl9iYmJiYmJiYi0xMTExLTIyMjItMzMzMy00NDQ0NDQ0NDQ0NDQiLCJmIjpbImNyZWF0b3IiLCJ2aXAiLCJ0cmFuc2xhdG9yIl0sImlhdCI6MTc2NDI4ODAwMCwiZXhwIjowLCJuIjoiVGVzdCJ9.547Q9SdnUxYz-GZdROhhotGDDMMr2vCMNJYXPBmtNTqMjVh9CUVqLbtJC6dtShKIogzhjt0G3ehosxU9AOwuAg';
/** kanonische Tag-Liste – identisch im App-Test (tests/backend.test.js, „9.0: Tags“) */
const T_TAGS = 'supporter,mod,creator,beta,vip,partner,event,artist,translator,dev,streamer,og';
// fester TEST-Besitzer-Schlüssel (Seed = sha256("vrc-nexus-test-owner-key-do-not-use")) – Zertifikate unterschreibt die App (Node), hier nur prüfen
const T_OWNER_PUB = 'MCowBQYDK2VwAyEAqW5BKpJ1LK0ytyZaKxxeilH5SXRwbygScomqOd3+7ac=';
const T_CERT = 'NXS1.eyJ2IjoxLCJwdWIiOiJNQ293QlFZREsyVndBeUVBMXZCVHJHaWE1Y0ozY3Iza2RYczVFNk5ac1RXeWw0aHlqMjRoWnk3MVZrND0iLCJpYXQiOjE3NjQyODgwMDAsImV4cCI6NDEwMjQ0NDgwMCwicHVycG9zZSI6Im5leHVzLWxpYyJ9.BEgihYTr_6ujF4dFSIHg4rRbvx_xIFF8afpYySgfW-6WA3x6oyxsVrJxNFm1Cro1dvw48BN0zfcMK5hSHQC0DA';
const T_CERT_EXPIRED = 'NXS1.eyJ2IjoxLCJwdWIiOiJNQ293QlFZREsyVndBeUVBMXZCVHJHaWE1Y0ozY3Iza2RYczVFNk5ac1RXeWw0aHlqMjRoWnk3MVZrND0iLCJpYXQiOjE3MDAwMDAwMDAsImV4cCI6MTcwMDAwMDAwMSwicHVycG9zZSI6Im5leHVzLWxpYyJ9.7zQtiE040TVyZxFm28rEwcTsFK_a8gqQMcDP85pcHOQ9XwMpKke5RUPF1XUF2FytLaow5rgAJqhGbTaA4f9iBg';
const T_CERT_WRONG = 'NXS1.eyJ2IjoxLCJwdWIiOiJNQ293QlFZREsyVndBeUVBMXZCVHJHaWE1Y0ozY3Iza2RYczVFNk5ac1RXeWw0aHlqMjRoWnk3MVZrND0iLCJpYXQiOjE3NjQyODgwMDAsImV4cCI6NDEwMjQ0NDgwMCwicHVycG9zZSI6Im5leHVzLWxpYyJ9.wdl6yJCbG3fC48SUbvFw6QGFpzNhN7eEuqLqvnPq8xb5foEwldDhKF2G24n4M7btwRUpvCvRNOOrDyFifhH1Bw';
putenv('NEXUS_WARN_TEST_PUBKEY=' . T_OWNER_PUB);   // wie ein fest eingebauter Besitzer-Schlüssel (nur Test)
putenv('GN_NEXUS_LIC_KEY');
putenv('GN_NEXUS_LIC_KEY_FILE=' . $tmp . '/keine-datei');   // nie /etc/ghostnode des Testrechners benutzen

require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/nexus_tabs.php';
require __DIR__ . '/../../inc/admin/lic_tab.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function payload(string $tok): array { return json_decode(nw_b64u(explode('.', $tok)[1]), true) ?: []; }

$db = nl_db();
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
// ---------- Migration 3: Tabelle aus Schema 2 → neue Spalten + Protokoll ----------
nx_db();
if (db_is_mysql()) foreach (['nexus_accounts', 'nexus_devices'] as $tb) $db->exec('DELETE FROM ' . $tb);
$db->exec('DROP TABLE IF EXISTS lic_keys');
$db->exec('DROP TABLE IF EXISTS lic_log');
$db->exec("CREATE TABLE lic_keys (id TEXT PRIMARY KEY, uid TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', roles TEXT NOT NULL DEFAULT '', iat INTEGER NOT NULL DEFAULT 0,
    exp INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '', revoked INTEGER NOT NULL DEFAULT 0, revoked_src TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0,
    last_check INTEGER NOT NULL DEFAULT 0, checks INTEGER NOT NULL DEFAULT 0, last_version TEXT NOT NULL DEFAULT '', token TEXT NOT NULL DEFAULT '')");
$db->prepare("INSERT INTO lic_keys (id, uid, roles, iat) VALUES ('alt000000001', 'usr_99999999-1111-2222-3333-444444444444', 'supporter', 1)")->execute();
set_setting('nexuslic_schema', '2');
set_setting('nexuswarn_revoked', '');
set_setting('nexuslic_server_cert', ''); set_setting('nexuslic_server_cert_revoked', '0');   // MySQL-Testdatenbank bleibt zwischen Läufen bestehen
nl_schema();
$cols = db_columns($db, 'lic_keys');
t(!array_diff(['src', 'issued_by', 'replaced_by', 'ext', 'token'], $cols) && in_array('lic_log', db_tables($db), true), 'Migration 3: neue Spalten + Tabelle lic_log (' . $engine . ')');
t(in_array(setting('nexuslic_schema', ''), ['3', '4', '5'], true) && (string)$db->query("SELECT src FROM lic_keys WHERE id = 'alt000000001'")->fetchColumn() === 'app', 'Migration 3: alte Einträge bleiben (Quelle „app“)');

// ---------- Tags: gleiche Liste wie die App, nur Abzeichen, Kontrast ----------
t(implode(',', array_keys(NL_TAGS)) === T_TAGS, 'Tags: Liste identisch mit der App (' . implode(',', array_keys(NL_TAGS)) . ')');
t(NL_ROLES === ['supporter', 'mod', 'creator', 'beta'] && !isset(NL_TAGS['owner']), 'Tags: Rollen unverändert, „owner“ kein Tag');
$lum = function (string $h) { $c = array_map(fn($i) => hexdec(substr($h, $i, 2)) / 255, [1, 3, 5]); $c = array_map(fn($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c); return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2]; };
$cr = fn($a, $b) => (max($lum($a), $lum($b)) + 0.05) / (min($lum($a), $lum($b)) + 0.05);
$low = array_filter(NL_TAGS + ['owner' => NL_OWNER_TAG], fn($m) => $cr($m[2], '#0b1118') < 4.5 || $cr($m[2], '#131d2b') < 4.5);
t(!$low, 'Tag-Farben: Kontrast ≥ 4,5:1 auf Karte und Hover (hig.css) ' . json_encode(array_keys($low)));

// ---------- ohne Server-Schlüssel: Ausstellen aus, Rest geht ----------
$U = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-444444444444';
t(!nl_can_sign() && nw_server_pub() === '', 'ohne Server-Schlüssel: nicht eingerichtet');
t(throws(fn() => nl_issue($U('a'), ['vip'], 30, 'A', '', 'test'), '/Kein Server-Schlüssel/'), 'ohne Server-Schlüssel: Ausstellen abgelehnt');
nl_admin_revoke('alt000000001', true, 'web:test');
t(in_array('alt000000001', nl_revoked(), true), 'ohne Server-Schlüssel: Sperren geht weiter');
nl_admin_revoke('alt000000001', false, 'web:test');
$_SESSION = [];
ob_start(); admin_lic_view(); $html = ob_get_clean();
t(str_contains($html, 'Kein Server-Schlüssel eingerichtet') && str_contains($html, '<fieldset disabled class="lic-fs">') && str_contains($html, 'ghostnode update'), 'Admin: klarer Hinweis, Formulare gesperrt');

// ---------- mit (Test-)Server-Schlüssel ----------
putenv('GN_NEXUS_LIC_KEY=' . T_SEED_B64);
t(nl_can_sign() && nw_server_pub() === T_PUB, 'Server-Schlüssel aus der Umgebung, öffentlicher Teil stimmt');
$fx = nl_sign(['v' => 1, 'id' => 'web000000001', 'uid' => $U('b'), 'f' => ['creator', 'vip', 'translator'], 'iat' => 1764288000, 'exp' => 0, 'n' => 'Test']);
t($fx === T_FIXTURE, 'Kreuztest: PHP-Unterschrift = fester Testschlüssel der App (Ed25519 deterministisch)');
putenv('GN_NEXUS_LIC_KEY');
$kf = $tmp . '/nexus-lic.key'; file_put_contents($kf, T_SEED_B64 . "\n");
putenv('GN_NEXUS_LIC_KEY_FILE=' . $kf);
t(nw_server_pub() === T_PUB, 'Server-Schlüssel aus Datei (wie /etc/ghostnode/nexus-lic.key)');
$a = nw_auth(T_FIXTURE);
t($a['by'] === 'server' && $a['uid'] === $U('b') && !$a['admin'] && !$a['owner'], 'nw_auth: Web-Schlüssel gültig, Herkunft „server“, keine Admin-Rechte');
$modTok = nl_sign(['v' => 1, 'id' => 'web00000000m', 'uid' => $U('2'), 'f' => ['mod'], 'iat' => time(), 'exp' => 0, 'n' => '']);
t(throws(fn() => nw_auth($modTok)), 'nw_auth: Moderator-Schlüssel vom Server-Schlüssel wird NIE angenommen');
$evil = 'NXK1.' . explode('.', T_FIXTURE)[1] . '.' . b64u(sodium_crypto_sign_detached(explode('.', T_FIXTURE)[1], sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));
t(throws(fn() => nw_auth($evil), '/ungültig/'), 'nw_auth: fremd unterschrieben → ungültig');

// ---------- Ausstellen ----------
t(throws(fn() => nl_issue($U('a'), ['mod', 'vip'], 30, '', '', 'web:test'), '/Moderator/'), 'Ausstellen: „mod“ abgelehnt');
foreach (['owner', 'Besitzerin', 'admin'] as $bad) t(throws(fn() => nl_issue($U('a'), [$bad], 30, '', '', 'web:test'), '/kein vergebbares Tag/'), 'Ausstellen: „' . $bad . '“ abgelehnt');
t(throws(fn() => nl_issue($U('a'), ['quatsch'], 30, '', '', 'web:test'), '/Mindestens/'), 'Ausstellen: nur unbekannte Tags → abgelehnt');
t(throws(fn() => nl_issue('kein-uid', ['vip'], 30, '', '', 'web:test'), '/VRChat-User-ID/'), 'Ausstellen: ungültige VRChat-ID abgelehnt');
$iss = nl_issue('https://vrchat.com/home/user/' . strtoupper($U('a')), ['supporter', 'vip', 'translator', 'quatsch'], 30, 'Alice', '=HYPERLINK("x")', 'web:tester');
$row = nl_row($iss['id']);
$p = payload($iss['token']);
t($row && $row['src'] === 'web' && $row['uid'] === $U('a') && $row['roles'] === 'supporter,vip,translator' && $row['issued_by'] === 'web:tester' && $row['token'] === '' && nl_token_get($row) === $iss['token'], 'Ausstellen: Eintrag (Quelle Webseite, Profil-Link → ID, unbekanntes Tag fällt weg)');
t($p['uid'] === $U('a') && $p['f'] === ['supporter', 'vip', 'translator'] && abs($p['exp'] - (time() + 30 * 86400)) < 5 && nw_auth($iss['token'])['kid'] === $iss['id'], 'Ausstellen: signierter NXK1-Schlüssel (30 Tage) ist gültig');
t(nl_token_ok($iss['token'], $iss['id'], $U('a')), 'Ausstellen: Zustellung über a=mine möglich');
t(nl_tags_for($U('a')) === ['supporter', 'vip', 'translator'], 'Profil-Abzeichen: neue Tags sichtbar');

// a=mine (Nexus-Konto mit derselben VRChat-ID)
$tok = bin2hex(random_bytes(32));
$db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'A', ?, ?, '', 0, 0, 0, 0)")->execute([$U('a'), time(), time()]);
$db->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen) VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $tok), $U('a'), 'Test', time(), time()]);
$m = nl_mine($tok);
t(array_column($m['keys'], 'id') === [$iss['id']] && $m['keys'][0]['token'] === $iss['token'], 'a=mine: Web-Schlüssel wird an die eigene VRChat-ID zugestellt');

// ---------- Verlängern ----------
$ex = nl_extend($iss['id'], 90, 'web:tester');
$r2 = nl_row($iss['id']);
t($ex['id'] === $iss['id'] && $ex['exp'] >= (int)$row['exp'] + 90 * 86400 - 5 && (int)$r2['ext'] === 1 && nl_token_get($r2) === $ex['token'] && $r2['token'] === '' && payload($ex['token'])['exp'] === $ex['exp'], 'Verlängern: gleiche ID, +90 Tage ab altem Ablauf, neuer Schlüssel gespeichert');
t(nw_auth($ex['token'])['kid'] === $iss['id'], 'Verlängern: neuer Schlüssel gültig');
t(nl_extend($iss['id'], 0, 'web:tester')['exp'] === 0, 'Verlängern: unbegrenzt');

// ---------- App-Schlüssel (Moderator) bleibt Handarbeit ----------
$db->prepare("INSERT INTO lic_keys (id, uid, name, roles, iat, exp, updated, src) VALUES ('app0000000md', ?, 'Moddy', 'mod,event', ?, 0, ?, 'app')")->execute([$U('d'), time(), time()]);
t(throws(fn() => nl_extend('app0000000md', 30, 'web:t'), '/App/') && throws(fn() => nl_set_tags('app0000000md', ['vip'], 'web:t'), '/Moderator/'), 'Moderator-Schlüssel: Verlängern/Tags ändern nur in der App');
t(throws(fn() => nl_user_tags($U('d'), ['vip'], 0, '', '', 'web:t'), '/Moderator/'), 'Tags je Person: Moderator-Schlüssel wird nicht ersetzt');

// ---------- Tags ändern (je Schlüssel) ----------
$ch = nl_set_tags($iss['id'], ['creator', 'og'], 'web:tester');
$old = nl_row($iss['id']); $nw = nl_row($ch['id']);
t((int)$old['revoked'] === 1 && $old['revoked_src'] === 'web' && $old['replaced_by'] === $ch['id'] && $old['token'] === '' && $old['token_enc'] === '' && in_array($iss['id'], nl_revoked(), true), 'Tags ändern: alter Schlüssel gesperrt + „ersetzt durch“');
t($nw['roles'] === 'creator,og' && $nw['uid'] === $U('a') && (int)$nw['exp'] === 0 && $nw['name'] === 'Alice', 'Tags ändern: neuer Schlüssel, gleiche Person, gleicher Ablauf, Name bleibt');
t(throws(fn() => nw_auth($ex['token']), '/gesperrt/'), 'Tags ändern: alter Schlüssel wird überall abgelehnt');
t(nl_tags_for($U('a')) === ['creator', 'og'], 'Profil-Abzeichen: nur noch die neuen Tags');
t(array_column(nl_mine($tok)['keys'], 'id') === [$ch['id']], 'a=mine: nur noch der neue Schlüssel');
// ---------- Tags je Person ----------
$ut = nl_user_tags($U('a'), ['vip', 'streamer'], 0, '', '', 'web:tester');
t($ut['changed'] && nl_row($ch['id'])['replaced_by'] === $ut['id'] && nl_tags_for($U('a')) === ['vip', 'streamer'], 'Tags je Person: gültiger Schlüssel wird ersetzt');
$un = nl_user_tags($U('e'), ['dev'], 365, 'Eve', '', 'web:tester');
t(!$un['changed'] && nl_row($un['id'])['roles'] === 'dev' && abs((int)nl_row($un['id'])['exp'] - (time() + 365 * 86400)) < 5, 'Tags je Person: ohne Schlüssel → neu ausgestellt');

// ---------- Sperren / Entsperren / Notiz ----------
nl_admin_revoke($un['id'], true, 'web:tester');
t(nl_status(nl_row($un['id'])) === 'revoked' && in_array($un['id'], nl_revoked(), true) && throws(fn() => nl_extend($un['id'], 30, 'web:t'), '/entsperren/'), 'Sperren: gesperrt, Verlängern verlangt erst Entsperren');
nl_admin_revoke($un['id'], false, 'web:tester');
t(nl_status(nl_row($un['id'])) === 'valid' && !in_array($un['id'], nl_revoked(), true), 'Entsperren');
nl_set_note($un['id'], 'Eve E.', 'Discord eve', 'web:tester');
t(nl_row($un['id'])['note'] === 'Discord eve' && nl_row($un['id'])['name'] === 'Eve E.', 'Notiz/Name geändert');
$log = nl_log_list(100);
$acts = array_column($log, 'action');
t(!array_diff(['Ausgestellt', 'Verlängert', 'Tags geändert', 'Gesperrt', 'Entsperrt', 'Notiz geändert'], $acts) && $log[0]['actor'] === 'web:tester', 'Protokoll: jede Aktion mit Wer/Was/Wann');

// ---------- Status, Filter ----------
$db->prepare("INSERT INTO lic_keys (id, uid, name, roles, iat, exp, updated, src) VALUES ('app00000soon', ?, 'Soon', 'beta', ?, ?, ?, 'app'), ('app000000old', ?, 'Old', 'vip', ?, ?, ?, 'app')")
    ->execute([$U('f'), time(), time() + 3 * 86400, time(), $U('f'), time() - 99, time() - 10, time()]);
t(nl_status(nl_row('app00000soon')) === 'expiring' && nl_status(nl_row('app000000old')) === 'expired', 'Status: läuft bald ab / abgelaufen');
t(array_column(nl_admin_list(['status' => 'expiring']), 'id') === ['app00000soon'] && count(nl_admin_list(['src' => 'web'])) === 4, 'Filter: Status und Quelle');
t(array_column(nl_admin_list(['q' => 'discord eve']), 'id') === [$un['id']] && array_column(nl_admin_list(['tag' => 'streamer']), 'id') === [$ut['id']], 'Suche (Notiz) und Tag-Filter');

// ---------- CSV ----------
$csv = nl_csv(nl_admin_list());
$lines = array_map(fn($l) => str_getcsv($l, ';', '"', '\\'), array_filter(explode("\n", substr($csv, 3))));
t(str_starts_with($csv, "\xEF\xBB\xBF") && $lines[0][0] === 'Schlüssel-ID' && count($lines) === count(nl_admin_list()) + 1, 'CSV: Kopfzeile + alle Schlüssel');
t(str_contains($csv, "'=HYPERLINK") && !preg_match('/;=HYPERLINK/', $csv) && !str_contains($csv, 'NXK1.'), 'CSV: keine Formel-Einschleusung, keine Schlüssel selbst');

// ---------- Abgleich der Besitzer-App überschreibt Web-Schlüssel nicht ----------
$sy = nl_sync_apply(['uid' => 'owner-test', 'owner' => true], [
    ['id' => $ut['id'], 'uid' => $U('a'), 'name' => 'Überschrieben', 'f' => ['beta'], 'iat' => 1, 'exp' => 5, 'note' => 'x', 'revoked' => false, 'token' => ''],
    ['id' => 'app00000new1', 'uid' => $U('0'), 'name' => 'Gina', 'f' => ['supporter'], 'iat' => time(), 'exp' => 0, 'note' => '', 'revoked' => false]]);
$w = nl_row($ut['id']);
t($w['roles'] === 'vip,streamer' && $w['name'] === 'Alice' && nl_token_get($w) !== '' && (int)$w['exp'] === 0, 'Abgleich: Web-Schlüssel bleibt unverändert (Tags, Name, Zustellung)');
t(nl_row('app00000new1')['src'] === 'app', 'Abgleich: App-Schlüssel kommen wie bisher an');
$wid = array_column($sy['web'], 'id');
t(in_array($ut['id'], $wid, true) && !in_array('app00000new1', $wid, true) && $sy['server_pub'] === T_PUB && !str_contains(json_encode($sy), 'NXK1.'), 'Abgleich: Antwort enthält Web-Schlüssel (nur Inhalt) + öffentlichen Server-Schlüssel');
nl_sync_apply(['uid' => 'owner-test', 'owner' => true], [['id' => $ut['id'], 'uid' => $U('a'), 'f' => ['vip'], 'revoked' => true]]);
t(nl_status(nl_row($ut['id'])) === 'revoked' && nl_row($ut['id'])['revoked_src'] === 'app', 'Abgleich: Sperre aus der App gilt auch für Web-Schlüssel');

// ---------- Admin-Ansicht ----------
$_SESSION = ['lic_new' => ['id' => $un['id'], 'token' => 'NXK1.x.y']];
ob_start(); admin_lic_view(); $html = ob_get_clean();
t(str_contains($html, 'class="grid lic-grid"') && preg_match_all('/class="panel sz-(s|m|l|xl)/', $html) >= 6 && !preg_match('/max-width/i', $html), 'Admin: 4er-Raster (sz-m/sz-xl), keine max-width');
t(str_contains($html, T_PUB) && !str_contains($html, T_SEED_B64) && str_contains($html, 'noch nicht bestätigt') && str_contains($html, nl_fingerprint(T_PUB)), 'Admin: öffentlicher Server-Schlüssel sichtbar, geheimer nie');
t(str_contains($html, 'NXK1.x.y') && !isset($_SESSION['lic_new']) && !str_contains($html, $ch['token']), 'Admin: neuer Schlüssel genau einmal, gespeicherte Schlüssel nie');
t(!str_contains($html, 'name="tags[]" value="mod"') && str_contains($html, 'name="tags[]" value="translator"'), 'Admin: „Moderator“ nicht vergebbar, neue Tags wählbar');

// ---------- Zertifikat der Besitzerin für den Server-Schlüssel (NXS1) ----------
t(nl_cert_check(T_CERT)['pub'] === T_PUB, 'Zertifikat: von der App (Test-Besitzer-Schlüssel) unterschrieben → gültig (Kreuztest)');
t(throws(fn() => nl_cert_check(T_CERT_EXPIRED), '/abgelaufen/'), 'Zertifikat: abgelaufen → abgelehnt');
t(throws(fn() => nl_cert_check(T_CERT_WRONG), '/Besitzerin/'), 'Zertifikat: falscher Unterzeichner (Server-Schlüssel) → abgelehnt');
t(throws(fn() => nl_cert_check('NXS1.' . explode('.', T_CERT)[1] . 'x.' . explode('.', T_CERT)[2])), 'Zertifikat: verändert → abgelehnt');
t(nl_cert_status()['state'] === 'none' && nl_cert_public() === ['server_cert' => '', 'server_cert_revoked' => false, 'server_pub' => T_PUB], 'Zertifikat: anfangs keins');
$own = ['uid' => 'owner-test', 'owner' => true];
$r = nl_sync_apply($own, [], ['server_cert' => T_CERT]);
t($r['cert'] === 'stored' && $r['server_cert'] === T_CERT && nl_cert_status()['state'] === 'ok', 'Abgleich der Besitzerin: Zertifikat gespeichert, passt zum aktuellen Server-Schlüssel');
$r = nl_sync_apply($own, [], ['server_cert' => T_CERT_WRONG]);
t(str_starts_with($r['cert'], 'rejected') && nl_cert_public()['server_cert'] === T_CERT, 'Abgleich: falsches Zertifikat abgelehnt, altes bleibt (Abgleich läuft trotzdem)');
$r = nl_sync_apply($own, [], ['server_cert' => T_CERT_EXPIRED]);
t(str_starts_with($r['cert'], 'rejected') && nl_cert_public()['server_cert'] === T_CERT, 'Abgleich: abgelaufenes Zertifikat abgelehnt');
$r = nl_sync_apply($own, [], ['server_cert_revoked' => true]);
t($r['cert'] === 'withdrawn' && nl_cert_public() === ['server_cert' => '', 'server_cert_revoked' => true, 'server_pub' => T_PUB] && nl_cert_status()['state'] === 'withdrawn', 'Zurückziehen: Zertifikat weg, Kennzeichen „zurückgezogen“');
nl_sync_apply($own, [], ['server_cert' => T_CERT]);
t(nl_cert_public() === ['server_cert' => T_CERT, 'server_cert_revoked' => false, 'server_pub' => T_PUB], 'erneut bestätigt');
t(array_slice(array_column(nl_log_list(20), 'action'), 0, 2) === ['Server-Schlüssel bestätigt', 'Server-Zertifikat zurückgezogen'], 'Protokoll: Bestätigen/Zurückziehen');
ob_start(); admin_lic_view(); $html = ob_get_clean();
t(str_contains($html, 'von der Besitzerin bestätigt bis ' . date('d.m.Y', 4102444800)), 'Admin: Zertifikat sichtbar');

// ---------- HTTP: Rechte + Herkunft (eingebauter PHP-Server, gleiche Datenbank) ----------
$sdb = site_db();
$mkrole = function (array $perms) use ($sdb) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['LicT' . bin2hex(random_bytes(3))]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UA = ['lic' => auth_create('lic' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'licenses.manage']), 'Lic'), 'adm' => auth_create('adm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access']), 'Adm')];
t(in_array('licenses.manage', role_permissions(1, true), true) && isset(PERMISSIONS['licenses.manage']), 'Recht licenses.manage existiert, Administratoren haben es');
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/nexuslic.php") === 0) { require "nexuslic.php"; exit; } require "admin.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), ['GN_NEXUS_LIC_KEY_FILE' => $kf]);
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
$login = function (string $k) use ($UA, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $UA[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
$count = fn() => (int)$db->query('SELECT COUNT(*) FROM lic_keys')->fetchColumn();
try {
    $before = $count();
    $r = req('/admin.php', '', ['tab' => 'nx_lic', 'action' => 'lic_issue', 'uid' => $U('1'), 'tags' => ['vip'], 'days' => 30], $same);
    t($r['code'] !== 302 && $count() === $before && !str_contains($r['body'], 'lic-grid'), 'ohne Anmeldung: nur Anmeldeseite, nichts ausgestellt');
    $ja = $login('adm');
    $r = req('/admin.php', $ja, ['tab' => 'nx_lic', 'action' => 'lic_issue', 'uid' => $U('1'), 'tags' => ['vip'], 'days' => 30], $same);
    t($r['code'] === 403 && $count() === $before, 'Admin ohne licenses.manage: 403, nichts ausgestellt');
    $r = req('/admin.php', $ja, ['tab' => 'nx_lic', 'action' => 'lic_revoke', 'id' => $un['id'], 'on' => '1'], $same);
    t($r['code'] === 403 && nl_status(nl_row($un['id'])) === 'valid', 'Admin ohne licenses.manage: Sperren 403');
    $r = req('/admin.php?tab=nx_lic', $ja);
    t(!str_contains($r['body'], 'lic-grid') && !str_contains($r['body'], 'tab=nx_lic"'), 'Admin ohne licenses.manage: Bereich unsichtbar');
    $r = req('/admin.php?tab=nx_lic&export=csv', $ja);
    t(!str_contains($r['body'], 'Schlüssel-ID;'), 'Admin ohne licenses.manage: kein CSV');
    $jl = $login('lic');
    $r = req('/admin.php', $jl, ['tab' => 'nx_lic', 'action' => 'lic_issue', 'uid' => $U('1'), 'tags' => ['vip'], 'days' => 30], ['Origin: https://boese.example']);
    t($r['code'] === 403 && $count() === $before, 'fremde Herkunft (Origin): 403, nichts ausgestellt');
    $r = req('/admin.php', $jl, ['tab' => 'nx_lic', 'action' => 'lic_issue', 'uid' => $U('1'), 'tags' => ['vip'], 'days' => 30], ['Referer: https://boese.example/form']);
    t($r['code'] === 403 && $count() === $before, 'fremde Herkunft (Referer): 403');
    $r = req('/admin.php', $jl, ['tab' => 'nx_lic', 'action' => 'lic_issue', 'uid' => $U('1'), 'name' => 'Hank', 'tags' => ['vip', 'event'], 'days' => 30], $same);
    $hk = $db->prepare('SELECT * FROM lic_keys WHERE uid = ?'); $hk->execute([$U('1')]); $hrow = $hk->fetchAll(PDO::FETCH_ASSOC)[0] ?? null;   // Cursor schließen (SQLite: sonst alter Lesestand)
    t($r['code'] === 302 && $hrow && $hrow['roles'] === 'vip,event' && $hrow['src'] === 'web' && str_starts_with((string)$hrow['issued_by'], 'web:'), 'mit licenses.manage: ausgestellt (302 zurück zum Bereich)');
    t(!str_contains($r['head'], 'NXK1.'), 'Weiterleitung enthält den Schlüssel nicht (nur in der Sitzung)');
    $r = req('/admin.php?tab=nx_lic', $jl);
    t($r['code'] === 200 && str_contains($r['body'], 'lic-grid') && str_contains($r['body'], nl_token_get($hrow)), 'Bereich sichtbar, neuer Schlüssel einmal angezeigt');
    $r = req('/admin.php?tab=nx_lic', $jl);
    t(nl_token_get($hrow) !== '' && !str_contains($r['body'], nl_token_get($hrow)), '… und beim nächsten Aufruf nicht mehr');
    $r = req('/admin.php', $jl, ['tab' => 'nx_lic', 'action' => 'lic_issue', 'uid' => $U('1'), 'tags' => ['mod'], 'days' => 30], $same);
    t($r['code'] === 302 && str_contains(urldecode($r['head']), 'Moderator'), 'Moderator über die Webseite: abgelehnt mit Hinweis');
    $r = req('/admin.php', $jl, ['tab' => 'nx_lic', 'action' => 'lic_revoke', 'id' => $hrow['id'], 'on' => '1'], $same);
    t(nl_status(nl_row((string)$hrow['id'])) === 'revoked', 'mit licenses.manage: gesperrt');
    $r = req('/admin.php?tab=nx_lic&export=csv&status=revoked', $jl);
    t($r['code'] === 200 && stripos($r['head'], 'text/csv') !== false && str_contains($r['body'], (string)$hrow['id']) && !str_contains($r['body'], $un['id']), 'CSV-Export mit Filter');
    $r = req('/nexuslic.php?a=serverkey', '', []);
    $j = json_decode($r['body'], true);
    t(($j['pub'] ?? '') === T_PUB && !empty($j['configured']) && empty($j['pinned']) && !str_contains($r['body'], T_SEED_B64) && ($j['server_cert'] ?? '') === T_CERT, 'a=serverkey: nur öffentlicher Schlüssel + Zertifikat');
    $j = json_decode(req('/nexuslic.php?a=revoked', '', [])['body'], true);
    t(($j['server_cert'] ?? '') === T_CERT && ($j['server_cert_revoked'] ?? null) === false && is_array($j['ids'] ?? null), 'a=revoked: Zertifikat für den 6-h-Abgleich der Apps');
    $r = req('/nexuslic.php?a=sync', '', ['key' => 'quatsch', 'server_cert_revoked' => true]);
    t($r['code'] >= 400 && nl_cert_public()['server_cert'] === T_CERT, 'Zurückziehen ohne Besitzer-Schlüssel: abgelehnt');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
