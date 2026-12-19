<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Profilseite der Webseite in der Community-Ansicht „GhostProfile“ (community.php?v=profile, Baustein me_profile_form() aus
 * inc/modules/me.php, Speichern über me_profile_save()) – nur Testkonten, Wegwerf-Ordner, kein Netz außer 127.0.0.1.
 * Geprüft: Gast, ohne CSRF-Token, mit Token (303, gespeichert), fremdes Konto unmöglich (Identität nur aus der Sitzung), Fehler behalten die
 * Eingaben, Konto ohne community.use darf sein Webseiten-Profil bearbeiten, keine VRChat-Felder in der Community (Freigaben bleiben erhalten),
 * me.php?tab=profile zeigt weiter dasselbe Formular und speichert wie bisher.
 *   php tools/tests/community_webprofile_test.php   (SQLite)     php tools/ci/my.php tools/tests/community_webprofile_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gncwp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/me.php';
require_once __DIR__ . '/_csrf.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$A = auth_create('gcwa' . $tag, 'Test-Passwort-123!', $role('GCWA', ['community.use']), 'GC Web A');
$B = auth_create('gcwb' . $tag, 'Test-Passwort-123!', $role('GCWB', ['community.use']), 'GC Web B');
$P = auth_create('gcwp' . $tag, 'Test-Passwort-123!', $role('GCWP', []), 'GC Web Plain');

$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo "ok"; exit; }'
    . ' if (in_array($f, ["community.php", "me.php"], true)) { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '3']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $path, string $jar = '', ?array $post = null, bool $csrf = true) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $hdr = ['Origin: http://127.0.0.1:' . $port];
    if ($jar !== '' && $csrf) $hdr = array_merge($hdr, test_csrf_hdr($tmp . '/' . $jar));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr];
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $tmp . '/' . $jar; $o[CURLOPT_COOKIEFILE] = $tmp . '/' . $jar; }
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$code, substr($r, 0, $hs), substr($r, $hs)];
};
$http('/__login?uid=' . $A, 'ja'); $http('/__login?uid=' . $B, 'jb'); $http('/__login?uid=' . $P, 'jp');
$bio = fn(int $u) => (string)(me_get($u)['d']['bio'] ?? '');
$form = fn(array $x = []) => array_merge(['gcweb' => 'profile', 'public' => '1', 'slug' => 'gcw' . $GLOBALS['tag'], 'bio' => 'Hallo aus der Community', 'links' => 'https://example.org/a', 'signal' => '', 'signal_vis' => 'none', 'pub' => ['since', 'bio']], $x);

// Anzeige
[$c, , $b] = $http('/community.php?v=profile', 'ja');
t($c === 200 && str_contains($b, 'name="gcweb"') && str_contains($b, 'name="slug"') && str_contains($b, 'name="bio"') && str_contains($b, 'name="pub[]"') && str_contains($b, 'name="_csrf"') && str_contains($b, 'action="community.php?v=profile#webprofile"'), 'Profil-Ansicht: Formular mit den Feldern von me.php und CSRF-Feld');
t(!str_contains($b, 'name="pub[]" value="vrc_name"') && !str_contains($b, 'name="pub[]" value="online"') && !preg_match('~VRChat|Nexus-Konto~', (string)strstr($b, '<main')), 'Profil-Ansicht: keine VRChat-Felder/-Texte');
[$c, , $bm] = $http('/me.php?tab=profile', 'ja');
t($c === 200 && str_contains($bm, 'name="action" value="profile"') && str_contains($bm, 'name="pub[]" value="vrc_name"') && str_contains($bm, 'name="slug"'), 'me.php?tab=profile: gleiches Formular, mit VRChat-Feldern wie bisher');

// Schutz
[$c] = $http('/community.php?v=profile', '', $form());
t(in_array($c, [302, 403], true) && $bio($A) === '', 'Gast-POST: abgewiesen, nichts gespeichert');
[$c] = $http('/community.php?v=profile', 'ja', $form(), false);
t($c === 403 && $bio($A) === '', 'ohne CSRF-Token: 403, nichts gespeichert');
[$c, $h] = $http('/community.php?v=profile', 'ja', $form());
t($c === 303 && preg_match('~^Location: community\.php\?v=profile&saved=1\s*$~mi', $h) === 1 && $bio($A) === 'Hallo aus der Community' && me_get($A)['public'] === 1 && me_get($A)['slug'] === 'gcw' . $tag, 'mit Token: gespeichert, Weiterleitung (303) zur Ansicht');
[$c, , $b] = $http('/community.php?v=profile&saved=1', 'ja');
t(str_contains($b, '✓ Profil gespeichert.') && str_contains($b, 'Hallo aus der Community') && str_contains($b, '/u/gcw' . $tag), 'nach dem Speichern: Hinweis und Anzeige des gespeicherten Profils');

// fremdes Konto unmöglich
$before = [$bio($B), me_get($B)['slug']];
$http('/community.php?v=profile', 'ja', $form(['uid' => (string)$B, 'user_id' => (string)$B, 'id' => (string)$B, 'slug' => 'gcx' . $tag, 'bio' => 'Übernahme?']));
t([$bio($B), me_get($B)['slug']] === $before && $bio($A) === 'Übernahme?', 'fremde Konto-Kennung im Formular wird ignoriert (nur die Sitzung zählt)');

// Fehler behält Eingaben (Konto A hat jetzt die Adresse gcx<tag>)
$http('/community.php?v=profile', 'jb', $form(['slug' => 'gcb' . $tag, 'bio' => 'B Text']));
t(me_get($B)['slug'] === 'gcb' . $tag && $bio($B) === 'B Text', 'Konto B: eigene freie Adresse geht');
[$c, , $b] = $http('/community.php?v=profile', 'jb', $form(['slug' => 'gcx' . $tag, 'bio' => 'Eingabe bleibt stehen']));
t($c === 200 && str_contains($b, 'schon vergeben') && str_contains($b, 'Eingabe bleibt stehen') && $bio($B) === 'B Text' && me_get($B)['slug'] === 'gcb' . $tag, 'doppelte Adresse: Fehler 200 mit Hinweis, Eingaben bleiben im Formular, nichts überschrieben');
[$c, , $b] = $http('/community.php?v=profile', 'jb', $form(['slug' => 'x']));
t($c === 200 && str_contains($b, '3–24 Zeichen') && $bio($B) === 'B Text', 'ungültige Adresse: Fehler, nichts gespeichert');

// Konto ohne community.use: Webseiten-Profil geht, Community-Teil nicht
[$c, , $b] = $http('/community.php?v=profile', 'jp');
t($c === 200 && str_contains($b, 'name="gcweb"') && !str_contains($b, 'data-pane="profile"'), 'Konto ohne community.use: Webseiten-Profil bearbeitbar, kein Community-Profil');
[$c, $h] = $http('/community.php?v=profile', 'jp', $form(['slug' => 'gcp' . $tag, 'bio' => 'Plain']));
t($c === 303 && $bio($P) === 'Plain', 'Konto ohne community.use: Speichern geht');
// JSON-Weg bleibt hinter community.use
[$c] = $http('/community.php', 'jp', ['act' => 'me']);
t($c === 403, 'JSON-Aktionen bleiben hinter community.use (403)');

// VRChat-Freigaben bleiben beim Speichern in der Community erhalten
$d = me_get($A)['d']; $d['pub'] = ['since', 'bio', 'vrc_name', 'online']; me_put($A, $d);
[, , $bp] = $http('/community.php?v=profile', 'ja');   // wie der Browser: versteckte Freigaben aus dem Formular mitschicken
preg_match_all('~<input type="hidden" name="pub\[\]" value="([a-z_]+)">~', $bp, $hm);
t(!array_diff(['vrc_name', 'online'], $hm[1]), 'Formular trägt schon gesetzte VRChat-Freigaben als versteckte Felder');
$http('/community.php?v=profile', 'ja', $form(['slug' => 'gcx' . $tag, 'bio' => 'Mit Freigaben', 'pub' => array_merge(['since', 'bio'], $hm[1])]));
$pub = me_get($A)['d']['pub'] ?? [];
t(in_array('vrc_name', $pub, true) && in_array('online', $pub, true) && in_array('bio', $pub, true), 'VRChat-Freigaben bleiben erhalten (versteckte Felder), obwohl die Community sie nicht zeigt');

// me.php speichert wie bisher
[$c, , $b] = $http('/me.php', 'ja', ['tab' => 'profile', 'action' => 'profile', 'public' => '1', 'slug' => 'gcx' . $tag, 'bio' => 'Über me.php', 'links' => '', 'pub' => ['since']]);
t($c === 200 && str_contains($b, 'Profil gespeichert.') && $bio($A) === 'Über me.php' && me_get($A)['d']['pub'] === ['since'], 'me.php?tab=profile speichert unverändert (Meldung, Text, Freigaben)');

if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
