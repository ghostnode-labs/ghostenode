<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostVoice V5 „Code für Mumble-Programm“ (inc/modules/voiceext.php, voice_sync, Karte in der Ansicht „Sprachräume“): Einstellung je
 * Wert, Rechte, „Ansicht als Rolle“, Sperren, nie 18+, 300 s, einmalig, Begrenzung, Abgleich (ext_off, ext), Verschieben, kein Code im HTML/Protokoll.
 * Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, Test-Schlüssel. Kein Mumble-Server, kein Netz.
 *   php tools/tests/gcvoiceext_test.php      (SQLite)      php tools/ci/my.php tools/tests/gcvoiceext_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnvx-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$AUTH = 'test-auth-' . bin2hex(random_bytes(24));
foreach (['GN_VOICE_AUTH_SECRET' => $AUTH, 'GN_VOICE_HOST' => 'voice.test.invalid', 'GN_VOICE_KEYS_FILE' => $tmp . '/none.json'] as $k => $v) putenv("$k=$v");
test_2fa_boot($tmp);
ob_start();
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/core/webauthn.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/voice.php';
require_once $root . '/inc/modules/voiceext.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/admin/voice_tab.php';
require_once $root . '/inc/admin/voicemod_tab.php';
ob_end_flush();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): array { try { $f(); } catch (WaError $e) { return [$e->status, $e->getMessage()]; } catch (Throwable $e) { return [-1, get_class($e) . ': ' . $e->getMessage()]; } return [0, '']; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); vo_schema(); cl_db(); vrc_gid_merges_schema(); nc_db();

$PW = 'Test-Passwort-123!'; $tag = bin2hex(random_bytes(3));
$owner = auth_create('vxown' . $tag, $PW, 1, 'Zora Besitzerin');
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare("INSERT INTO roles (name, description, color, kind, position) VALUES (?, '', '#38d5e6', 'normal', 3)")->execute([$name . $tag]);
    $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rMem = $role('mit', ['community.use']); $rNo = $role('ohne', ['vrcx.access']); $rVad = $role('vad', ['community.use', 'voice.admin', 'voice.moderate']);
$mk = fn(string $k, int $r) => auth_create('vx' . $k . $tag, $PW, $r, 'Name ' . $k);
$mem = $mk('mem', $rMem); $noperm = $mk('no', $rNo); $vad = $mk('vad', $rVad); $banned = $mk('ban', $rMem); $comm = $mk('comm', $rMem); $locked = $mk('lock', $rMem); $gone = $mk('off', $rMem); $many = $mk('viel', $rMem);
foreach ([$vad, $mem] as $u) { acc18_apply($u, 30, 'Test-Freigabe', 'test'); acc18_set_nsfw(user_load($u), true); }
$L = fn(int $u) => user_load($u);
foreach ([$mem, $vad, $banned, $comm, $locked, $many, $owner] as $u) gid_who($L($u));
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$gone]);
$db->prepare("INSERT INTO bans (user_id, label, kind, state, created) VALUES (?, 'Test', 'perm', 'active', ?)")->execute([$banned, time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$banned, time()]);
nc_db()->prepare("INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, 0, 1, '', '', ?)")->execute(['gn_' . $comm, time()]);
$db->prepare("INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, 0, 'Zu laut', ?, ?)")->execute([$locked, $owner, time()]);

$code = fn(int $u) => vx_issue($L($u));
$pl = fn(array $r) => vo_token_verify($r['password'], $AUTH, 'voice.test.invalid');
$sync = function () { $d = vo_sync_export(); return [$d['server'], array_column($d['users'], null, 'uid')]; };
// Die Mengenbremse (nw_rate_over) zählt je Uhr-Minute in Dateien: Zähler leeren; vor Zählprüfungen auf eine frische Minute warten
$reset = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); };
$fresh = function () { if ((int)date('s') > 40) sleep(61 - (int)date('s')); };

// ---------- Einstellung ----------
t(vo_setting('foreign_clients') === 'admin' && vx_policy() === 'admin', 'ausgeliefert: nur Voice-Admins');
t(err(fn() => $code($mem))[0] === 403 && !vx_visible($L($mem)) && vx_visible($L($vad)), 'admin: Mitglied kein Code und keine Karte, Voice-Admin ja');
$r = $code($vad); $p = $pl($r);
t(is_array($p) && in_array('gn_ext', $p['groups'], true) && in_array('gn_admin', $p['groups'], true) && !in_array('gn_v18', $p['groups'], true), 'Admin mit Verified 18+: Code mit gn_ext, nie gn_v18');
t($p['exp'] - $p['iat'] === 300 && $r['ttl'] === 300 && $r['expires'] === $p['exp'] && (int)$db->query('SELECT expires - created FROM voice_tokens WHERE user_id = ' . $vad)->fetchColumn() === 300, 'gültig 300 s (Token und Tabelle)');
t(array_keys($r) === ['host', 'port', 'username', 'password', 'expires', 'ttl', 'now'], 'Antwort nur mit dem Nötigen');
$jti = $p['jti'];
t(vo_sync_post(['op' => 'consume', 'jti' => $jti, 'uid' => $vad])['ok'] === true && vo_sync_post(['op' => 'consume', 'jti' => $jti, 'uid' => $vad])['ok'] === false, 'einmalig: beim zweiten Mal abgelehnt');
$o = $pl($code($owner));
t(in_array('gn_ext', $o['groups'], true) && !in_array('gn_v18', $o['groups'], true), 'auch die Besitzerin: nie 18+');
$app = $pl(vo_issue($L($vad)));
t(in_array('gn_v18', $app['groups'], true) && !in_array('gn_ext', $app['groups'], true) && $app['exp'] - $app['iat'] === VO_TTL, 'App-Token unverändert (18+, 120 s, ohne gn_ext)');
$audit = implode(' ', $db->query('SELECT detail FROM voice_audit')->fetchAll(PDO::FETCH_COLUMN));
t(str_contains($audit, 'Mumble-Programm') && !str_contains($audit, 'gnv1') && !str_contains($audit, substr($r['password'], 5, 30)), 'Protokoll nennt die Art, nie den Code');

vo_set(['foreign_clients' => 'members']); $reset();
t(in_array('gn_ext', $pl($code($mem))['groups'], true) && vx_visible($L($mem)), 'members: Mitglied bekommt Code und Karte');
t(!in_array('gn_v18', $pl($code($mem))['groups'], true), 'Mitglied mit 18+: Code trotzdem ohne gn_v18');
t(err(fn() => $code($noperm))[0] === 403 && !vx_visible($L($noperm)), 'ohne community.use: nichts');
$prev = ['preview' => ['role' => 'x', 'real_role' => 'y'], 'permissions' => ['community.use', 'voice.admin']] + $L($vad);
t(!vx_visible($prev) && err(fn() => vx_issue($prev)) === [403, 'Nicht während „Ansicht als Rolle“.'], '„Ansicht als Rolle“: keine Karte, kein Code');
foreach (['GhostNode-Bann' => $banned, 'Community-Sperre' => $comm, 'deaktiviert' => $gone] as $k => $u) t(err(fn() => $code($u))[0] === 403, "$k: kein Code");
$e = err(fn() => $code($locked));
t($e[0] === 403 && str_starts_with($e[1], 'Sprach-Sperre'), 'Sprach-Sperre: kein Code, mit Grund');
$reset();
$fresh();
foreach ([1, 2, 3] as $i) $code($many);
t(err(fn() => $code($many))[0] === 429, 'Begrenzung: höchstens ' . VX_RATE . ' Codes je Konto und Minute');
t(err(fn() => $code($mem))[0] === 0, '… andere Konten nicht betroffen');

vo_set(['foreign_clients' => 'none']); $reset();
t(err(fn() => $code($vad))[0] === 403 && !vx_visible($L($vad)) && err(fn() => $code($mem))[0] === 403, 'none: niemand, auch keine Admins');

// ---------- Not-Aus, Wartung ----------
vo_set(['foreign_clients' => 'members']); $reset();
set_setting('discord_nsfw_off', '1');
t(err(fn() => $code($mem))[0] === 403 && err(fn() => $code($vad))[0] === 403 && $sync()[0]['ext_off'] === true, 'Not-Aus: kein Code, Abgleich meldet ext_off');
set_setting('discord_nsfw_off', '0');
set_setting('maintenance', '1');
t(err(fn() => $code($mem))[0] === 403 && $sync()[0]['ext_off'] === true, 'Wartung: ebenso');
set_setting('maintenance', '0');
vo_set(['enabled' => '0']); t(err(fn() => $code($mem))[0] === 403 && $sync()[0]['ext_off'] === true && !vx_visible($L($mem)), 'Sprachräume aus: ebenso'); vo_set(['enabled' => '1']);

// ---------- Abgleich ----------
[$srv, $u] = $sync();
t($srv['foreign_clients'] === 'members' && $srv['ext_off'] === false, 'Abgleich: Regel members, ext_off aus');
t(!isset($u[$mem]['ext']) && !isset($u[$vad]['ext']) && !in_array('gn_ext', $u[$mem]['groups'], true), 'Berechtigte ohne „ext“; gn_ext steht nie im Abgleich');
$db->prepare("INSERT INTO voice_tokens (jti_hash, user_id, host, created, expires) VALUES (?, ?, '', ?, ?)")->execute([hash('sha256', 'x' . $comm), $comm, time(), time()]);
[, $u] = $sync();
t(($u[$comm]['ext'] ?? null) === false && $u[$comm]['active'] === true, 'Community-Sperre: „ext“ false (nur fremde Programme)');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$rMem, 'community.use']);
[, $u] = $sync();
t(($u[$mem]['ext'] ?? null) === false, 'community.use entzogen: „ext“ false');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rMem, 'community.use']);
// gebündelt gelesene Kennungen (nc_person_prime) ändern kein Ergebnis: je Konto wie einzeln berechnet, auch bei Sperre an einer früheren VRChat-ID
$old = $mk('alt', $rMem); gid_who($L($old)); $vOld = 'usr_12121212-1111-2222-3333-' . substr(md5('alt' . $tag), 0, 12);
vrc_save_account($old, ['id' => $vOld, 'displayName' => 'Alt'], ['auth' => 'x']); nx_account_ensure($vOld, 'Alt', 'Test');
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$old]);   // getrennt: die Verbindungs-Geschichte bleibt
nc_db()->prepare("INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, 0, 1, '', '', ?)")->execute([$vOld, time()]);
$db->prepare("INSERT INTO voice_tokens (jti_hash, user_id, host, created, expires) VALUES (?, ?, '', ?, ?)")->execute([hash('sha256', 'y' . $old), $old, time(), time()]);
[, $u] = $sync(); $diff = [];
foreach ($u as $id => $x) {
    if (!$x['active']) continue;
    $g = vo_user_ctx($db->query('SELECT * FROM users WHERE id = ' . (int)$id)->fetch(PDO::FETCH_ASSOC))['groups'];
    if ($g !== $x['groups'] || (vx_blocked($L($id), true) !== '') !== isset($x['ext'])) $diff[] = $id;
}
t(!$diff && ($u[$old]['ext'] ?? null) === false && count($u) > 5, 'Abgleich gebündelt = je Konto einzeln (' . count($u) . ' Konten)' . ($diff ? ': ' . implode(',', $diff) : ''));
vo_set(['foreign_clients' => 'admin']);
[$srv, $u] = $sync();
t($srv['foreign_clients'] === 'admin' && !isset($u[$mem]['ext']), 'admin: Mitglieder trennt schon die Regel');

// ---------- Zentrale ----------
foreach (['members' => 'members', 'none' => 'none', 'admin' => 'admin', 'alle' => 'admin', '' => 'admin'] as $in => $want) {
    admin_voice_post('vo_settings_save', ['enabled' => '1', 'foreign_clients' => $in]);
    if (vo_setting('foreign_clients') !== $want) break;
}
t(vo_setting('foreign_clients') === 'admin', 'Zentrale: nur admin, members, none');
admin_voice_post('vo_settings_save', ['enabled' => '1', 'foreign_clients' => 'members']);
t(vo_setting('foreign_clients') === 'members', 'Zentrale: auf members umstellbar');

// ---------- Verschieben (V4): fremde Programme nie nach 18+ ----------
$db->prepare("INSERT INTO voice_channels (name, kind, mumble_id, see, adult) VALUES ('Offen', 'manual', 3, '[]', 0)")->execute(); $open = (int)$db->lastInsertId();
$db->prepare("INSERT INTO voice_channels (name, kind, mumble_id, see, adult) VALUES ('Rotlicht', 'manual', 4, '[]', 1)")->execute(); $adult = (int)$db->lastInsertId();
$sight = ['all' => vo_channels_all(), 'seen' => [$open => true, $adult => true], 'adult' => true];
t(isset(vm_move_targets($sight, $mem, 0, 'app')[$adult]) && !isset(vm_move_targets($sight, $mem, 0, 'mumble')[$adult]) && isset(vm_move_targets($sight, $mem, 0, 'mumble')[$open]), 'Ziele für ein Mumble-Programm ohne 18+-Kanäle');

vo_auto_sync(); $v18 = (int)$db->query("SELECT id FROM roles WHERE slug = 'verified18'")->fetchColumn();
$ch = array_column(vo_sync_export()['channels'], null, 'id'); $rc = array_values(array_filter(vo_channels_all(), fn($c) => $c['kind'] === 'role' && $c['ref'] === (string)$v18))[0] ?? null;
t($v18 > 0 && $rc && $rc['adult'] === 1 && $ch[$rc['id']]['server_name'] === 'R-' . $rc['id'] && $ch[$rc['id']]['acl']['require'] === ['gn_v18'] && !preg_grep('~18\s*\+~', array_column($ch, 'server_name')), 'Raum der Rolle „Verified 18+“: geschützt, am Sprachserver neutraler Name');
t(!array_filter(vo_channels_all(), fn($c) => $c['kind'] === 'role' && $c['ref'] !== (string)$v18 && $c['adult']), '… andere Rollen-Räume unverändert');

// ---------- Seite ----------
$view = function (?array $me): string { ob_start(); include dirname(__DIR__, 2) . '/inc/views/gc/voice.php'; return (string)ob_get_clean(); };
$html = $view($L($mem));
t(str_contains($html, 'id="gvxGet"') && str_contains($html, 'Nach jeder Trennung') && str_contains($html, 'nur mit Zustimmung') && !str_contains($html, 'gnv1') && !preg_match('~<script|\son\w+=~i', $html), 'Karte mit Hinweisen, ohne Code und ohne Inline-Skript');
t(!preg_match('~18\s*\+|🔞|nsfw~iu', $html) && !preg_match('~18\s*\+|🔞|nsfw~iu', (string)file_get_contents($root . '/docs/hilfe/de/ghostvoice.md') . file_get_contents($root . '/assets/i18n/site-gc-v5.tsv')), 'Karte, Hilfe und Wörterbuch verraten nichts von geschützten Räumen');
vo_set(['foreign_clients' => 'admin']);
t(!str_contains($view($L($mem)), 'gvx') && !str_contains($view($L($mem)), 'Mumble-Programm') && str_contains($view($L($vad)), 'id="gvxGet"'), 'ohne Recht steht nichts davon im HTML');
vo_set(['foreign_clients' => 'none']); t(!str_contains($view($L($vad)), 'gvx'), 'none: auch für Admins nichts');
$cp = (string)file_get_contents($root . '/community.php');
t(strpos($cp, "guard_post('community.use')") < strpos($cp, "'voiceext_code'") && str_contains($cp, "header('Cache-Control: no-store')"), 'Aktion nur im POST-Zweig (CSRF, Recht), Antwort no-store');
$js = (string)file_get_contents($root . '/assets/js/gc-voice-ext.js');
t(!preg_match('~localStorage|sessionStorage|console\.|indexedDB~', $js) && str_contains($js, 'pagehide'), 'Skript: Code nur im Speicher der Seite');

// ---------- über community.php per HTTP (CSRF, Sitzung, Kopfzeilen) ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); ' . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $f = ltrim((string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); if (!empty($_GET["preview"])) $_SESSION["auth"]["preview"] = (int)$_GET["preview"]; require_once "inc/core/websec.php"; echo csrf_token(); exit; }'
    . ' if ($f === "community.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $jar, string $path, ?array $post = null, array $head = []) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 120, CURLOPT_COOKIEJAR => $tmp . '/jar-' . $jar, CURLOPT_COOKIEFILE => $tmp . '/jar-' . $jar, CURLOPT_HTTPHEADER => $head]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $len = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$code, substr($r, $len), substr($r, 0, $len)];
};
$origin = 'Origin: http://127.0.0.1:' . $port;
$client = function (string $jar, int $uid, int $preview = 0) use ($http, $origin): Closure {
    [, $csrf] = $http($jar, '/__login?uid=' . $uid . ($preview ? '&preview=' . $preview : ''));
    $head = ['X-CSRF-Token: ' . trim($csrf), $origin, 'Accept: application/json'];
    return fn() => $http($jar, '/community.php', ['act' => 'voiceext_code'], $head);
};
$noCode = fn(array $r) => !str_contains($r[1], 'gnv1');
$noStore = fn(array $r) => (bool)preg_match('/^Cache-Control:[^\r\n]*no-store/mi', $r[2]);
$db->prepare("DELETE FROM voice_locks WHERE user_id = ?")->execute([$locked]);
vo_set(['foreign_clients' => 'members']); $reset();
$asMem = $client('mem', $mem); $asVad = $client('vad', $vad); $asNo = $client('no', $noperm);
$r = $asMem(); $j = json_decode($r[1], true);
t($r[0] === 200 && is_array($p = vo_token_verify((string)($j['password'] ?? ''), $AUTH, 'voice.test.invalid')) && in_array('gn_ext', $p['groups'], true) && !in_array('gn_v18', $p['groups'], true) && $j['ttl'] === 300 && $noStore($r), 'HTTP members: Code, gn_ext ohne gn_v18, no-store');
t($j['username'] === vo_login_name(user_load($mem)), 'HTTP: Benutzername unverändert (keine Umschreibung der Antwort)');
$r = $http('mem', '/community.php', ['act' => 'voiceext_code'], [$origin, 'Accept: application/json']);
t($r[0] === 403 && $noCode($r), 'HTTP ohne CSRF-Token: 403, kein Code');
$r = $http('gast', '/community.php', ['act' => 'voiceext_code'], [$origin, 'Accept: application/json']);
t($r[0] !== 200 && $noCode($r), 'HTTP Gast: kein Code (' . $r[0] . ')');
$r = $asNo(); t($r[0] === 403 && $noCode($r), 'HTTP ohne community.use: 403');
$asPrev = $client('prev', $vad, $rMem); $r = $asPrev();
t($r[0] === 403 && $noCode($r) && str_contains($r[1], 'Ansicht als Rolle'), 'HTTP „Ansicht als Rolle“: 403, kein Code');
$lockedReq = $client('lock', $locked); $db->prepare("INSERT INTO voice_locks (user_id, until, reason, by_id, created) VALUES (?, 0, 'Zu laut', ?, ?)")->execute([$locked, $owner, time()]);
$r = $lockedReq(); t($r[0] === 403 && $noCode($r) && str_contains($r[1], 'Zu laut') && $noStore($r), 'HTTP Sprach-Sperre: 403 mit Grund');
$r = $client('comm', $comm)(); t($r[0] >= 400 && $noCode($r), 'HTTP Community-Sperre: kein Code (' . $r[0] . ')');
$r = $client('ban', $banned)(); t($r[0] !== 200 && $noCode($r), 'HTTP GhostNode-Bann: kein Code (' . $r[0] . ')');
vo_set(['foreign_clients' => 'admin']); $reset();
$r = $asMem(); t($r[0] === 403 && $noCode($r), 'HTTP admin: Mitglied 403'); $r = $asVad(); t($r[0] === 200 && !$noCode($r) && $noStore($r), 'HTTP admin: Voice-Admin bekommt den Code');
$tok = $db->query('SELECT COUNT(*) FROM voice_tokens WHERE user_id = ' . $vad)->fetchColumn();
set_setting('twofa_perms', '["voice.admin"]');
$r = $asVad(); t($r[0] === 403 && $noCode($r) && $db->query('SELECT COUNT(*) FROM voice_tokens WHERE user_id = ' . $vad)->fetchColumn() == $tok, 'HTTP Sprach-Recht auf der 2FA-Liste, Anmeldung ohne 2FA: kein Code (' . $r[0] . ')');
set_setting('twofa_perms', '');
vo_set(['foreign_clients' => 'none']);
$r = $asVad(); t($r[0] === 403 && $noCode($r), 'HTTP none: auch Voice-Admin 403');
vo_set(['foreign_clients' => 'members']); $reset();
$fresh(); $reset();
$codes = []; foreach ([1, 2, 3, 4] as $i) $codes[] = $asMem()[0];
t($codes === [200, 200, 200, 429], 'HTTP Begrenzung: ' . implode(',', $codes));
t(!str_contains((string)@file_get_contents($tmp . '/srv.log'), 'gnv1'), 'Server-Protokoll ohne Code');
proc_terminate($proc);

// ---------- Sperrliste nicht lesbar (zuletzt) ----------
vo_set(['foreign_clients' => 'members']); $reset();
nc_db()->exec('DROP TABLE comm_sanctions');   // letzter Test, nichts wiederherzustellen
t(err(fn() => $code($mem))[0] !== 0, 'Community-Sperren nicht lesbar: kein Code');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
