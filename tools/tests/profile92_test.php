<?php
/**
 * Tests für 9.2 „Öffentliche Profilseiten mit eigener Adresse“ und die Foren-Kopplung (Scope „presence“, WoltLab) – nur Testdaten.
 *   php tools/tests/profile92_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/profile92_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet dafür kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnprof-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/me.php';
require __DIR__ . '/../../inc/modules/oauth.php';
require __DIR__ . '/../../inc/modules/vrchat.php';
require __DIR__ . '/../../inc/modules/federation.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
me_schema(); oa_schema(); oidc_schema();
$tag = bin2hex(random_bytes(3));
$role = (function () use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['ProfT' . $tag]); return (int)$db->lastInsertId(); })();
$A = auth_create('pa' . $tag, 'Test-Passwort-123!', $role, 'Anna Test');
$B = auth_create('pb' . $tag, 'Test-Passwort-123!', $role, 'Bea Test');
$C = auth_create('pc' . $tag, 'Test-Passwort-123!', $role, 'Cleo Test');
$slugA = 'anna-' . $tag; $slugB = 'bea-' . $tag; $slugC = 'cleo-' . $tag;
$vrcA = 'usr_' . str_repeat('a', 8) . '-1111-2222-3333-' . str_repeat('4', 12);
// VRChat-Verbindung + Status der Desktop-App (VRChat läuft) für A; NIE echte Konten
vrc_db()->prepare('DELETE FROM accounts WHERE user_id IN (?, ?, ?)')->execute([$A, $B, $C]);
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$A, $vrcA, 'AnnaVR', '', time()]);
vrc_db()->prepare('DELETE FROM client_state WHERE user_id IN (?, ?, ?)')->execute([$A, $B, $C]);
vrc_db()->prepare('INSERT INTO client_state (user_id, client_id, updated, state) VALUES (?, 0, ?, ?)')->execute([$A, time(), json_encode(['running' => true, 'world_id' => 'wrld_geheim', 'world_name' => 'Geheime Welt', 'instance' => 'x~private'])]);
vrc_db()->prepare('INSERT INTO client_state (user_id, client_id, updated, state) VALUES (?, 0, ?, ?)')->execute([$B, time() - 3600, json_encode(['running' => true])]);
// 18+-Daten im Nexus-Konto von A – dürfen nirgends auftauchen
try { require_once __DIR__ . '/../../inc/modules/nexusacct.php'; nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vrcA]); nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'AnnaVR', ?, ?, '18+', ?, ?, 1, 0)")->execute([$vrcA, time(), time(), time(), time() + 86400]); } catch (Throwable $e) { echo "Hinweis: " . $e->getMessage() . "\n"; }

// ---------- Speichern & Freigaben ----------
// älteres Profil (vor 9.2): ohne Feld-Auswahl → wie bisher
me_put($C, ['bio' => 'Alt', 'links' => ['https://example.org/c'], 'show_role' => true], $slugC, 1);
$pc = me_public($slugC);
t($pc && $pc['bio'] === 'Alt' && $pc['links'] === ['https://example.org/c'] && $pc['role'] !== '' && $pc['since'] !== '', 'altes Profil ohne Auswahl: Text, Links, Rolle, Mitglied seit wie bisher');
t($pc['vrc_name'] === '' && $pc['vrc_url'] === '' && $pc['online'] === null && !$pc['index'], 'altes Profil: kein VRChat, kein Online-Status, noindex');
t(me_pub_fields([]) === ['since', 'bio', 'links'], 'Standard-Freigaben ohne Rolle');

try { me_profile_save($A, ['public' => 1, 'slug' => 'u']); $ok = false; } catch (RuntimeException $e) { $ok = true; }
t($ok, 'Adresse „u“ ist reserviert');
try { me_profile_save($A, ['public' => 1, 'slug' => 'a b']); $ok = false; } catch (RuntimeException $e) { $ok = true; }
t($ok, 'Adresse mit Leerzeichen abgelehnt');
me_profile_save($A, ['public' => 1, 'slug' => strtoupper($slugA), 'bio' => 'Hallo <b>Welt</b>', 'links' => 'https://example.org/a javascript:alert(1) http://unsicher.example', 'pub' => ['bio', 'vrc_name', 'online', 'quatsch']]);
$pa = me_public($slugA);
t($pa !== null && $pa['slug'] === $slugA, 'Adresse wird klein gespeichert und gefunden');
t(me_public(strtoupper($slugA)) !== null, 'Adresse groß geschrieben findet dasselbe Profil');
t($pa['fields'] === ['bio', 'vrc_name', 'online'], 'nur bekannte Felder werden gespeichert ' . json_encode($pa['fields']));
t($pa['links'] === [] && $pa['since'] === '' && $pa['role'] === '', 'nicht freigegebene Felder (Links, Mitglied seit, Rolle) bleiben leer');
t($pa['vrc_name'] === 'AnnaVR' && $pa['vrc_url'] === '', 'VRChat-Name freigegeben, Link (VRChat-ID) nicht');
t($pa['online'] === true, 'Online-Status: VRChat läuft (Status frisch)');
$json = json_encode($pa);
t(strpos($json, $vrcA) === false && stripos($json, 'wrld_') === false && stripos($json, 'Geheime') === false, 'keine VRChat-ID, keine Welt/Instanz in den öffentlichen Daten');
t(stripos($json, 'nsfw') === false && stripos($json, '18+') === false && stripos($json, 'age') === false && stripos($json, 'mail') === false, 'keine 18+-Daten und keine E-Mail');
t(me_get($A)['d']['links'] === ['https://example.org/a'], 'nur https-Links gespeichert');
me_profile_save($A, ['public' => 1, 'slug' => $slugA, 'bio' => 'Hallo', 'pub' => ['bio', 'vrc_link'], 'index' => 1]);
$pa = me_public($slugA);
t($pa['vrc_url'] === 'https://vrchat.com/home/user/' . $vrcA && $pa['vrc_name'] === '' && $pa['online'] === null, 'Link zum VRChat-Profil nur mit eigener Freigabe');
t($pa['index'] === true, 'Suchmaschinen: auf Wunsch erlaubt');
me_profile_save($B, ['public' => 0, 'slug' => $slugB, 'pub' => ['bio', 'online'], 'index' => 1, 'bio' => 'privat']);
t(me_public($slugB) === null, 'nicht öffentliches Profil → nicht gefunden');
t(empty(me_get($B)['d']['index']), 'ohne öffentliches Profil kein Index-Schalter');
try { me_profile_save($B, ['public' => 1, 'slug' => $slugA]); $ok = false; } catch (RuntimeException $e) { $ok = true; }
t($ok, 'vergebene Adresse wird abgelehnt');
me_profile_save($B, ['public' => 1, 'slug' => $slugB, 'pub' => ['online', 'vrc_name']]);
$pb = me_public($slugB);
t($pb['online'] === false, 'Online-Status: alter Status (1 h) gilt als offline');
t($pb['vrc_name'] === '', 'ohne VRChat-Verbindung kein VRChat-Name');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$B]);
t(me_public($slugB) === null, 'gesperrtes Konto → Profil nicht gefunden');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$B]);

// Föderation: Text nur, wenn freigegeben
me_profile_save($C, ['public' => 1, 'slug' => $slugC, 'bio' => 'Fed-Text', 'pub' => ['links'], 'federate' => 1]);
$fi = array_values(array_filter(fed_local_items(), fn($x) => $x['kind'] === 'profile' && $x['ref'] === $slugC));
t($fi && $fi[0]['text'] === '', 'Föderation: Text nicht freigegeben → leer');
me_profile_save($C, ['public' => 1, 'slug' => $slugC, 'bio' => 'Fed-Text', 'pub' => ['bio'], 'federate' => 1]);
$fi = array_values(array_filter(fed_local_items(), fn($x) => $x['kind'] === 'profile' && $x['ref'] === $slugC));
t($fi && $fi[0]['text'] === 'Fed-Text', 'Föderation: freigegebener Text');
$ex = me_export(user_load($A));
t(isset($ex['public_profile']['fields']) && $ex['public_profile']['index'] === true, 'Datenexport enthält Freigaben und Index-Schalter');

// ---------- Foren-Kopplung: OAuth (Code + Geheimnis) mit Scope „presence“ ----------
me_profile_save($A, ['public' => 1, 'slug' => $slugA, 'bio' => 'Hallo', 'pub' => ['bio', 'vrc_name', 'online']]);
[$app, $secret] = oa_app_create($C, 'Testforum ' . $tag, 'https://forum.example/index.php?vrc-nexus-link/', true);
$req = oa_check_request(['client_id' => $app['client_id'], 'redirect_uri' => 'https://forum.example/index.php?vrc-nexus-link/', 'scope' => 'presence', 'response_type' => 'code']);
t($req[1] === ['presence'], 'authorize: Scope „presence“ wird erkannt');
$code = oa_issue_code($req[0], $A, $req[1], $req[2], '');
$tok = oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $app['client_id'], 'client_secret' => $secret, 'redirect_uri' => $req[2]]);
t(preg_match('/^gno_[0-9a-f]{40}$/', $tok['access_token']) === 1 && $tok['scope'] === 'presence', 'token: Zugriffs-Token nur mit „presence“');
$stored = $db->prepare('SELECT key_hash FROM api_keys WHERE prefix = ?'); $stored->execute([substr($tok['access_token'], 0, 10)]);
$kh = (string)$stored->fetchColumn(); $stored->closeCursor();
t($kh === hash('sha256', $tok['access_token']), 'Token liegt nur als SHA-256 auf der Webseite');
$codeB = oa_issue_code($req[0], $B, $req[1], $req[2], '');
$tokB = oa_token(['grant_type' => 'authorization_code', 'code' => $codeB, 'client_id' => $app['client_id'], 'client_secret' => $secret, 'redirect_uri' => $req[2]])['access_token'];
$readKey = wa_create($A, 'nur lesen', ['read']);
$codeR = oa_issue_code($req[0], $A, ['read'], $req[2], '');
$tokRead = oa_token(['grant_type' => 'authorization_code', 'code' => $codeR, 'client_id' => $app['client_id'], 'client_secret' => $secret, 'redirect_uri' => $req[2]])['access_token'];

// ---------- eingebauter PHP-Server ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (preg_match("#^/u/#", $p)) { $_SERVER["SCRIPT_NAME"] = "/go.php"; require "go.php"; exit; }   // ohne mod_rewrite: 404-Seite leitet weiter
$f = ltrim($p, "/"); if (!in_array($f, ["u.php", "api.php"], true)) { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $method, string $path, ?array $json = null, array $hdr = []): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr];
    if ($json !== null) { $o[CURLOPT_POSTFIELDS] = json_encode($json); $o[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json'; }
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $body = substr($r, $hs);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => $body, 'json' => json_decode($body, true)];
}

try {
    // Profilseite
    $r = req('GET', '/u.php?n=' . $slugA);
    t($r['code'] === 200 && strpos($r['body'], 'Anna Test') !== false && strpos($r['body'], 'Hallo') !== false, 'Profilseite: Name und Text');
    t(strpos($r['body'], 'AnnaVR') !== false && strpos($r['body'], 'Gerade in VRChat') !== false, 'Profilseite: freigegebener VRChat-Name und Online-Status');
    t(strpos($r['body'], $vrcA) === false && strpos($r['body'], 'Geheime') === false && strpos($r['body'], 'Mitglied seit') === false && strpos($r['body'], 'example.org/a') === false, 'Profilseite: keine VRChat-ID, keine Welt, keine nicht freigegebenen Felder');
    t(stripos($r['head'], 'X-Robots-Tag: noindex') !== false && strpos($r['body'], 'content="noindex, nofollow"') !== false, 'Profilseite: noindex (Standard)');
    t(strpos($r['body'], '<base href="/">') !== false && strpos($r['body'], 'nx-masonry') !== false && strpos($r['body'], 'sz-xl') !== false, 'Profilseite: base für /u/…, 4er-Raster mit Kartengrößen');
    me_profile_save($A, ['public' => 1, 'slug' => $slugA, 'bio' => 'Hallo', 'pub' => ['bio'], 'index' => 1]);
    $r = req('GET', '/u.php?n=' . $slugA);
    t(stripos($r['head'], 'X-Robots-Tag: index') !== false && strpos($r['body'], 'noindex') === false, 'Profilseite: Index nur auf Wunsch');
    $r = req('GET', '/u.php?n=' . $slugB . 'x');
    t($r['code'] === 404 && stripos($r['head'], 'noindex') !== false, 'unbekannte Adresse → 404, noindex');
    $r = req('GET', '/u.php?n=%3Cscript%3Ealert(7)%3C%2Fscript%3E');
    t($r['code'] === 404 && strpos($r['body'], 'alert(7)') === false, 'ungültige Adresse → 404 ohne Spiegelung');
    // /u/<adresse>
    $r = req('GET', '/u/' . $slugA);
    t($r['code'] === 302 && stripos($r['head'], 'Location: /u.php?n=' . $slugA) !== false, '/u/<adresse> ohne Rewrite → Weiterleitung auf u.php');
    $r = req('GET', '//evil.example/u/' . $slugA);
    t(stripos($r['head'], 'Location: //evil') === false, 'keine offene Weiterleitung über //fremd/u/…');
    $ht = (string)file_get_contents(__DIR__ . '/../../.htaccess');
    t(preg_match('#RewriteRule \^u/\(\[A-Za-z0-9\]\[A-Za-z0-9_-\]\{2,23\}\)/\?\$ u\.php\?n=\$1#', $ht) === 1, '.htaccess: Rewrite /u/<adresse> → u.php');

    // presence
    me_profile_save($A, ['public' => 1, 'slug' => $slugA, 'bio' => 'Hallo', 'pub' => ['bio', 'vrc_name', 'online']]);
    $r = req('GET', '/api.php?r=presence', null, ['Authorization: Bearer ' . $tok['access_token']]);
    $j = $r['json'];
    t($r['code'] === 200 && $j['id'] === $A && $j['name'] === 'Anna Test' && $j['online'] === true && $j['vrchat'] === ['name' => 'AnnaVR'], 'presence: freigegebene Felder ' . $r['body']);
    t(substr((string)$j['profile_url'], -strlen('/u/' . $slugA)) === '/u/' . $slugA, 'presence: Profiladresse /u/…');
    t(strpos($r['body'], $vrcA) === false && stripos($r['body'], 'bio') === false && stripos($r['body'], 'mail') === false && stripos($r['body'], 'nsfw') === false, 'presence: keine VRChat-ID, kein Text, keine E-Mail, kein 18+');
    $r = req('GET', '/api.php?r=presence', null, ['Authorization: Bearer ' . $tokB]);
    t($r['code'] === 200 && $r['json']['online'] === false && $r['json']['vrchat'] === null, 'presence: B – online freigegeben (aus), ohne VRChat');
    $r = req('GET', '/api.php?r=presence', null, ['Authorization: Bearer ' . $tokRead]);
    t($r['code'] === 403, 'presence: Token ohne Scope „presence“ → 403');
    $r = req('GET', '/api.php?r=me', null, ['Authorization: Bearer ' . $tok['access_token']]);
    t($r['code'] === 403, 'Forum-Token darf nicht „me“/„read“ (nur presence)');
    t(req('GET', '/api.php?r=presence')['code'] === 401, 'presence ohne Token → 401');
    // batch
    $r = req('POST', '/api.php?r=presence/batch', ['tokens' => [$tok['access_token'], $tokB, $tokRead, $readKey, 'quatsch', 7, 'gno_' . str_repeat('0', 40)]]);
    $it = $r['json']['items'] ?? [];
    t($r['code'] === 200 && count($it) === 7 && ($it[0]['id'] ?? 0) === $A && ($it[1]['id'] ?? 0) === $B, 'batch: gültige Token in gleicher Reihenfolge');
    t($it[2] === null && $it[3] === null && $it[4] === null && $it[5] === null && $it[6] === null, 'batch: ohne Scope, eigener API-Schlüssel, Müll, unbekannt → null');
    t(req('POST', '/api.php?r=presence/batch', ['tokens' => array_fill(0, 101, $tokB)])['code'] === 400, 'batch: höchstens 100 Token');
    // Widerruf (Forum trennt bzw. Person trennt in „Mein Bereich → Datenschutz“)
    oa_revoke_token($tokB);
    $r = req('POST', '/api.php?r=presence/batch', ['tokens' => [$tokB]]);
    t(($r['json']['items'] ?? ['x'])[0] === null, 'batch: widerrufenes Token → null');
    t(req('GET', '/api.php?r=presence', null, ['Authorization: Bearer ' . $tokB])['code'] === 401, 'presence: widerrufenes Token → 401');
    t(oa_revoke_grants($A, (int)$app['id']) >= 1 && req('GET', '/api.php?r=presence', null, ['Authorization: Bearer ' . $tok['access_token']])['code'] === 401, 'Person trennt das Forum → Token ungültig');
    $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$C]);
    $codeC = oa_issue_code($req[0], $C, ['presence'], $req[2], '');
    try { oa_token(['grant_type' => 'authorization_code', 'code' => $codeC, 'client_id' => $app['client_id'], 'client_secret' => $secret, 'redirect_uri' => $req[2]]); $ok = false; } catch (OaError $e) { $ok = true; }
    t($ok, 'gesperrtes Konto bekommt kein Token');
    $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$C]);
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log (Fehler) ---\n" . implode("\n", preg_grep('/Accepted|Closing|speculative|started/', explode("\n", (string)@file_get_contents($tmp . '/srv.log')), PREG_GREP_INVERT)) . "\n";
}

// ---------- Wörterbuch: keine doppelten Einträge ----------
$seen = []; $dup = [];
foreach (file(__DIR__ . '/../../assets/i18n/site.tsv', FILE_IGNORE_NEW_LINES) as $line) {
    if ($line === '' || strpos($line, '//') === 0) continue;
    $de = trim(explode("\t", $line)[0]);
    if (isset($seen[$de])) $dup[] = $de; $seen[$de] = 1;
}
t(!$dup, 'site.tsv ohne doppelte Einträge ' . implode(' | ', array_slice($dup, 0, 5)));
foreach (['Über mich', 'Gerade in VRChat', 'Foren-Kopplung', 'Profil auf VRChat öffnen ↗'] as $k) t(isset($seen[$k]) || isset($seen[rtrim($k, ' ↗')]), 'site.tsv: „' . $k . '“ übersetzt');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
