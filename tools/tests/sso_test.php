<?php
/**
 * Tests für die nahtlose Anmeldung (SSO) der eigenen Dienste: eigene Dienst-Apps (Gameserver-Panel, Mastodon) ohne Zustimmungs-Seite,
 * fremde Apps weiter mit Zustimmung, OIDC prompt=none / prompt=login, Recht + Sicherheitsstufe, Protokoll; RootAdmin → Admin
 * (tools/sso-admin.php) und die Anmelde-Zeilen der Admin-Karten. Nur Testdaten, Mock-Server (php -S) – keine echten Konten.
 *   php tools/tests/sso_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/sso_test.php          (dasselbe gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsso-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/admin/pelican_card.php';
require __DIR__ . '/../../inc/admin/mastodon_card.php';
$argv0 = $argv[0] ?? ''; require __DIR__ . '/../sso-admin.php';   // nur die Funktionen (Kommandozeilen-Teil läuft nur bei direktem Aufruf)

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) { foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} } set_setting('pelican_oidc_client', ''); set_setting('mastodon_oidc_client', ''); }
oidc_schema();

$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['SsoT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rp = $mkrole(['panel.access', 'social.access']);
$UA = auth_create('ssa' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $rp, 'Mit Recht');
$UB = auth_create('ssb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole([]), 'Ohne Recht');
$UC = auth_create('ssc' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $rp, 'Stufe 2FA');
$db->prepare("UPDATE users SET sec_level = '2fa', totp_secret = ? WHERE id = ?")->execute(['JBSWY3DPEHPK3PXP', $UC]);

$red = 'https://panel.site.test/auth/oauth/callback/ghostnode';
$pel = oidc_pelican_client($red);
$mst = oidc_mastodon_client('https://social.site.test/auth/auth/openid_connect/callback');
$pelApp = oa_app_by_client($pel['client_id']);
[$third] = oa_app_create($UA, 'Fremde App', 'https://fremd.example/cb', true);

// ---------- Funktionen ----------
t(oidc_first_party($pelApp) && oidc_first_party(oa_app_by_client($mst['client_id'])), 'eigene Dienst-Apps (Panel, Mastodon) gelten als eigene App');
t(!oidc_first_party($third) && !oidc_first_party(oa_app_by_client(OA_APPS_CLIENT)) && !oidc_first_party(['user_id' => 0, 'client_id' => 'gnc_' . str_repeat('0', 24)]), 'fremde App, eingebauter App-Zugang und unbekannte Kennung: keine eigene Dienst-App');
t(oidc_prompt(['prompt' => 'login consent']) === ['login', 'consent'] && oidc_prompt([]) === [] && oidc_prompt(['prompt' => 'quatsch none']) === ['none'], 'prompt: Werte erkannt, Unbekanntes ignoriert');
$thr = false; try { oidc_prompt(['prompt' => 'none login']); } catch (InvalidArgumentException $e) { $thr = true; }
t($thr, 'prompt=none zusammen mit anderen Werten → ungültig');

// ---------- HTTP (Mock-Server: oauth.php wie auf der Webseite) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' $u = $_SERVER["REQUEST_URI"];'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if (strpos($u, "/__testlogin2fa/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($u, 16))); $_SESSION["auth"]["factors"] = ["password", "totp"]; echo "ok"; exit; }'
    . ' if (strpos($u, "/__who") === 0) { require "inc/core/pages.php"; $x = current_user(); echo $x ? "uid=" . $x["id"] : "anon"; exit; }'
    . ' if (strpos($u, "/oauth.php") === 0) { $_SERVER["SCRIPT_NAME"] = "/oauth.php"; require "oauth.php"; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = ''): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = test_csrf_hdr($jar);
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $head = substr($r, 0, $hs);
    $loc = preg_match('/^Location:\s*(\S+)/mi', $head, $m) ? $m[1] : '';
    $q = []; parse_str((string)parse_url($loc, PHP_URL_QUERY), $q);
    return ['code' => $code, 'head' => $head, 'body' => substr($r, $hs), 'loc' => $loc, 'q' => $q];
}
$jar = function (int $uid, bool $fa = false) use ($tmp) { $j = $tmp . '/jar_' . $uid . ($fa ? 'f' : '') . '_' . bin2hex(random_bytes(2)); req(($fa ? '/__testlogin2fa/' : '/__testlogin/') . $uid, $j); return $j; };
$chal = rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 50), true)), '+/', '-_'), '=');
$q = ['r' => 'authorize', 'client_id' => $pel['client_id'], 'redirect_uri' => $red, 'response_type' => 'code', 'scope' => 'openid email profile', 'state' => 'st-123', 'nonce' => 'n0nce', 'code_challenge' => $chal, 'code_challenge_method' => 'S256'];
$url = fn(array $x) => '/oauth.php?' . http_build_query($x);
$audits = function (string $like) use ($db): int { $st = $db->prepare('SELECT COUNT(*) FROM audit_log WHERE action = ? OR detail LIKE ?'); $st->execute([$like, '%' . $like . '%']); return (int)$st->fetchColumn(); };
try {
    // eigene App, angemeldet, Recht da → sofort zurück mit Code (keine Zustimmungs-Seite)
    $ja = $jar($UA);
    $before = $audits('automatisch – eigene App');
    $r = req($url($q), $ja);
    t($r['code'] === 302 && str_starts_with($r['loc'], $red . '?') && preg_match('/^[0-9a-f]{48}$/', (string)($r['q']['code'] ?? '')) && ($r['q']['state'] ?? '') === 'st-123', 'eigene App: sofort zurück mit Code + state (' . $engine . ')');
    t(!str_contains($r['body'], 'value="allow"') && !str_contains($r['body'], 'möchte auf dein Konto'), 'eigene App: keine Zustimmungs-Seite');
    $tok = oa_token(['grant_type' => 'authorization_code', 'code' => (string)($r['q']['code'] ?? ''), 'redirect_uri' => $red, 'client_id' => $pel['client_id'], 'client_secret' => $pel['secret'], 'code_verifier' => str_repeat('v', 50)]);
    $pl = json_decode((string)base64_decode(strtr(explode('.', $tok['id_token'] ?? '..')[1], '-_', '+/')), true);
    t(($pl['sub'] ?? '') === (string)$UA && ($pl['nonce'] ?? '') === 'n0nce' && ($pl['aud'] ?? '') === $pel['client_id'], 'Code → id_token mit sub, nonce, aud (PKCE + Geheimnis wie bisher)');
    t($audits('automatisch – eigene App') === $before + 1, 'Protokoll: „App verbunden … (automatisch – eigene App)“');
    $r = req($url(['prompt' => 'consent'] + $q), $ja);
    t($r['code'] === 200 && str_contains($r['body'], 'value="allow"'), 'eigene App mit prompt=consent: Zustimmungs-Seite');

    // fremde App behält die Zustimmungs-Seite
    $q3 = ['r' => 'authorize', 'client_id' => $third['client_id'], 'redirect_uri' => 'https://fremd.example/cb', 'scope' => 'openid profile', 'state' => 's3'];
    $r = req($url($q3), $ja);
    t($r['code'] === 200 && str_contains($r['body'], 'value="allow"') && $r['loc'] === '', 'fremde App: weiterhin Zustimmungs-Seite, keine Weiterleitung');
    $r = req($url(['prompt' => 'none'] + $q3), $ja);
    t(str_starts_with($r['loc'], 'https://fremd.example/cb?') && ($r['q']['error'] ?? '') === 'consent_required' && ($r['q']['state'] ?? '') === 's3' && !isset($r['q']['code']), 'fremde App + prompt=none: consent_required an die App');

    // nicht angemeldet
    $r = req($url($q));
    t($r['code'] === 302 && str_starts_with($r['loc'], 'admin.php?next=oauth.php%3F') && str_contains(urldecode($r['loc']), 'client_id=' . $pel['client_id']), 'nicht angemeldet: Anmeldeseite mit Rückweg (next=oauth.php?…)');
    $next = urldecode(substr($r['loc'], strlen('admin.php?next=')));
    t((bool)preg_match('/^[A-Za-z0-9_\-]+\.php(\?[A-Za-z0-9_\-=&%.+#]*)?$/', $next), 'Rückweg übersteht safe_next/wn_next (Passwort, 2FA, Passkey, Discord)');
    $r = req($url(['prompt' => 'none'] + $q));
    t(str_starts_with($r['loc'], $red . '?') && ($r['q']['error'] ?? '') === 'login_required' && ($r['q']['state'] ?? '') === 'st-123', 'prompt=none, nicht angemeldet: login_required an die App (keine Seite)');
    $r = req($url(['prompt' => 'none login'] + $q), $ja);
    t(($r['q']['error'] ?? '') === 'invalid_request' && str_starts_with($r['loc'], $red), 'prompt=none login: invalid_request an die App');

    // Recht fehlt → kein Code, Fehlerseite (bzw. access_denied mit prompt=none)
    $jb = $jar($UB);
    $r = req($url($q), $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'fehlt die Freigabe') && $r['loc'] === '', 'ohne Recht panel.access: Fehlerseite, keine Weiterleitung mit Code');
    $r = req($url(['prompt' => 'none'] + $q), $jb);
    t(($r['q']['error'] ?? '') === 'access_denied' && !isset($r['q']['code']), 'ohne Recht + prompt=none: access_denied');

    // Sicherheitsstufe (2FA gewählt) bei dieser Anmeldung nicht erfüllt → kein Auto-Code
    $jc = $jar($UC);
    $r = req($url($q), $jc);
    t($r['code'] === 200 && str_contains($r['body'], 'Sicherheitsstufe') && $r['loc'] === '', 'Sicherheitsstufe nicht erfüllt: kein automatischer Code');
    $r = req($url(['prompt' => 'none'] + $q), $jc);
    t(($r['q']['error'] ?? '') === 'login_required', 'Sicherheitsstufe nicht erfüllt + prompt=none: login_required');
    $jc2 = $jar($UC, true);
    $r = req($url($q), $jc2);
    t(isset($r['q']['code']) && str_starts_with($r['loc'], $red), 'Sicherheitsstufe erfüllt (Passwort + Code): automatischer Code');

    // prompt=login: abmelden, neu anmelden, dann weiter
    $jl = $jar($UA);
    $r = req($url(['prompt' => 'login'] + $q), $jl);
    t($r['code'] === 302 && str_starts_with($r['loc'], 'admin.php?next=') && str_contains(urldecode($r['loc']), 'prompt=login'), 'prompt=login: zur Anmeldeseite (mit derselben Anfrage als Rückweg)');
    t(req('/__who', $jl)['body'] === 'anon', 'prompt=login: Webseiten-Sitzung wurde beendet');
    req('/__testlogin/' . $UA, $jl);   // neue Anmeldung in derselben Browser-Sitzung (Marke bleibt)
    $r = req($url(['prompt' => 'login'] + $q), $jl);
    t(isset($r['q']['code']) && str_starts_with($r['loc'], $red), 'prompt=login nach frischer Anmeldung: Code');
    $r = req($url(['prompt' => 'login'] + $q), $jl);
    t(str_starts_with($r['loc'], 'admin.php?next='), 'prompt=login: Marke gilt nur einmal (nächstes prompt=login meldet wieder ab)');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}

// ---------- RootAdmin → Admin (Webseiten-Teil von ghostnode sso admin-sync) ----------
$ua = user_load($UA); $ub = user_load($UB);
$subs = ssoa_subs("# Kommentar\n@" . $ua['username'] . "\n" . strtoupper($ub['username']) . "\ngibtsnicht\n\n", 'pelican');
t($subs === [strtolower($ua['username']) => (string)$UA], 'RootAdmin-Liste → sub nur für aktive Konten MIT Recht des Dienstes (ohne Recht, Unbekannte, Kommentare raus)');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UA]);
t(ssoa_subs($ua['username'], 'pelican') === [] && ssoa_user($ua['username']) === null, 'deaktiviertes Konto: kein sub (wird beim nächsten Abgleich kein Admin / Admin entzogen)');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$UA]);
$b = $audits('Dienst-Admin vergeben') + $audits('Dienst-Admin entzogen');
t(ssoa_log('pelican', ['granted' => [(string)$UA], 'revoked' => [(string)$UB, '', 'x; DROP']]) === 2, 'Protokoll: je vergebenem/entzogenem Admin ein Eintrag, ungültige subs ignoriert');
$st = $db->prepare("SELECT detail FROM audit_log WHERE action = 'Dienst-Admin vergeben' ORDER BY id DESC LIMIT 1"); $st->execute(); $det = (string)$st->fetchColumn();
t(str_contains($det, 'Gameserver-Panel') && str_contains($det, '@' . $ua['username']) && $audits('Dienst-Admin vergeben') + $audits('Dienst-Admin entzogen') === $b + 2, 'Protokoll-Eintrag nennt Dienst und Konto');
$tool = (string)file_get_contents(__DIR__ . '/../sso-admin.php');
t(str_contains($tool, "PHP_SAPI !== 'cli'") && !preg_match('/password|totp_secret|secret_hash/', $tool), 'tools/sso-admin.php: nur Kommandozeile, gibt keine Geheimnisse heraus');

// ---------- Admin-Karten: Anmelde-Zeilen ----------
$btn = fn(string $do, string $label, string $confirm = '', string $arg = '') => '<form data-do="' . $do . '" data-arg="' . $arg . '"><button>' . e($label) . '</button></form>';
$p = ['installed' => true, 'url' => 'https://panel.site.test', 'sso' => true, 'sso_auto' => true, 'admin_subs' => [(string)$UA]];
$h = sv_pelican_card($p, $btn, true, $UA);
t(str_contains($h, 'nur GhostID (automatisch)') && str_contains($h, 'ausgeblendet') && str_contains($h, 'data-do="pel_local_login" data-arg="an"') && str_contains($h, 'Eigene Anmeldung einblenden'), 'Panel-Karte: „nur GhostID (automatisch)“, Knopf „Eigene Anmeldung einblenden“ (Auftrag pel_local_login an)');
t(str_contains($h, 'https://panel.site.test/login?lokal=1') && str_contains($h, 'Notfall') && str_contains($h, 'RootAdmin = Panel-Admin (über GhostID-Anmeldung)'), 'Panel-Karte: Notfall-Zugang und „RootAdmin = Panel-Admin“');
t(str_contains($h, 'href="https://panel.site.test/admin" target="_blank"') && str_contains($h, '🔑 Panel-Admin öffnen') && !str_contains($h, 'einmal über GhostID anmelden'), 'Panel-Karte: RootAdmin (verknüpft) → Knopf „Panel-Admin öffnen“ in neuem Tab');
$h2 = sv_pelican_card(['sso_auto' => false] + $p, $btn, true, $UB);
t(str_contains($h2, 'GhostID + eigene') && str_contains($h2, 'data-arg="aus"') && str_contains($h2, 'einmal über GhostID anmelden, dann wirst du Admin'), 'Panel-Karte: eigene Anmeldung eingeblendet → Knopf ausblenden; nicht verknüpft → Hinweis');
$h3 = sv_pelican_card($p, $btn, false, $UA);
t(!str_contains($h3, 'Panel-Admin öffnen') && !str_contains(sv_pelican_card($p), '<form'), 'Panel-Karte: Admin-Knopf nur für RootAdmin, ohne Auftrags-Knopf keine Formulare');
$m = ['installed' => true, 'url' => 'https://social.site.test', 'domain' => 'social.site.test', 'sso' => true, 'sso_auto' => true, 'admin_subs' => []];
$hm = sv_mastodon_card($m, $btn, true, $UA);
t(str_contains($hm, 'data-do="mstdn_local_login"') && str_contains($hm, 'https://social.site.test/admin/dashboard') && str_contains($hm, '🔑 Mastodon-Verwaltung öffnen') && str_contains($hm, '/auth/sign_in?lokal=1') && str_contains($hm, 'einmal über GhostID anmelden'), 'Mastodon-Karte: Auftrag mstdn_local_login, Verwaltung öffnen, Notfall, Hinweis');
t(!str_contains(sv_pelican_card(['installed' => true, 'url' => 'https://panel.site.test', 'sso' => false], $btn, true, $UA), 'local_login'), 'ohne eingerichtetes SSO: kein Knopf zum Ein-/Ausblenden');

// ---------- Server-Aufträge: Liste + Argumente ----------
$tab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "'pel_local_login', 'mstdn_local_login'];") && str_contains($tab, "case 'pel_local_login': case 'mstdn_local_login': return in_array(\$arg, ['an', 'aus'], true);"), 'Server-Aufträge: pel_local_login / mstdn_local_login nur mit an|aus');
t(str_contains($tab, "if (!sv_is_superuser(\$me)) {   // normale Admins") && str_contains($tab, "if (sv_superuser_only(\$action, \$arg)) throw") && str_contains($tab, "'pel_local_login', 'mstdn_local_login', 'fw_open',"), 'Server-Aufträge: RootAdmin frei, normale Admins nur mit Code und nie eigene Anmeldung ein/aus');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
