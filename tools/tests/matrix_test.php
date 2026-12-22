<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 💬 GhostChat (Matrix) auf der Webseite: Recht chat.access (keine Vorgabe für Rollen, nur Systemrolle), OIDC-App „matrix“
 * (idempotent, genau eine Weiterleitung /_synapse/client/oidc/callback, Startseite = Element Web auf chat.<domain>, nur mit Recht,
 * gesperrte/gebannte/abgelaufene Konten nie), Liste für den Abgleich, /.well-known/matrix/* (Föderation aus → kein „server“),
 * Navigation „💬 Chat“ (Leiste, Mehr, Mein Bereich, Landing – nur wenn eingerichtet), Admin-Karte (nur system.manage, Aufträge nur über $btn),
 * Werkzeug tools/matrix-oidc.php. Nur Testdaten – kein echtes Synapse, keine echten Konten.
 *   php tools/tests/matrix_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/matrix_test.php (dieselben Tests gegen ein lokales Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmx-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/roles.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/modules/matrix.php';
require __DIR__ . '/../../inc/admin/matrix_card.php';
require_once __DIR__ . '/../../inc/core/sitenav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) {
    foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} }
    foreach (['pelican_oidc_client', 'mastodon_oidc_client', 'docs_oidc_client', 'nextcloud_oidc_client', 'pixelfed_oidc_client', 'matrix_oidc_client'] as $k) set_setting($k, '');
    $db->exec("DELETE FROM role_permissions WHERE permission = 'chat.access'");
}
set_setting('discord_nsfw_off', ''); set_setting('matrix_host', ''); set_setting('matrix_federation', '0');

// ---------- Recht ----------
t(isset(PERMISSIONS['chat.access']) && isset(ROLE_PERM_TITLES['chat.access']) && in_array('chat.access', role_permissions(1, true), true), 'Recht chat.access existiert (mit Kurztitel), Administratoren (Systemrolle) haben es (' . $engine . ')');
t(!preg_match('/nsfw|🔞|18\+/i', PERMISSIONS['chat.access'][0]) && str_contains(PERMISSIONS['chat.access'][0], 'jugendfrei') && str_contains(PERMISSIONS['chat.access'][0], 'nie mit Admin-Rechten'), 'Recht chat.access: jugendfrei, kein 18+-Bezug, Hinweis „nie Admin“');
t((int)$db->query("SELECT COUNT(*) FROM role_permissions WHERE permission = 'chat.access'")->fetchColumn() === 0, 'konservativ: keine Rolle bekommt chat.access von selbst (Besitzerin vergibt)');
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MxT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$RC = $mkrole(['chat.access']);
$UC = auth_create('mxu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $RC, 'Chat-Nutzerin');
$UO = auth_create('mxo' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['pixelfed.access', 'social.access']), 'Nur andere Dienste');
$UOFF = auth_create('mxs' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['chat.access']), 'Gesperrt');
$UBAN = auth_create('mxb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['chat.access']), 'Gebannt');
$UEXP = auth_create('mxe' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $RC, 'Abgelaufen');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UOFF]);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$UBAN, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$UBAN, time()]);
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $UEXP]);

// ---------- Chat-App (idempotent, Startseite chat.<domain>) ----------
$red = 'https://matrix.site.test/_synapse/client/oidc/callback';
$px = oidc_pixelfed_client('https://pixel.site.test/auth/oidc/callback');
$c1 = oidc_matrix_client($red, 'https://chat.site.test/');
$c2 = oidc_matrix_client($red, 'https://chat.site.test/');
$cnt = (int)$db->query('SELECT COUNT(*) FROM oauth_apps WHERE name = ' . $db->quote(OIDC_MATRIX_NAME))->fetchColumn();
t($c1['created'] && preg_match('/^gnc_[0-9a-f]{24}$/', $c1['client_id']) && preg_match('/^gns_[0-9a-f]{48}$/', $c1['secret']) && !$c2['created'] && $c2['secret'] === '' && $c2['client_id'] === $c1['client_id'] && $cnt === 1,
    'Chat-App: einmal angelegt, zweiter Lauf ohne neues Geheimnis');
t($c1['client_id'] !== $px['client_id'] && setting('matrix_oidc_client', '') === $c1['client_id'], 'Chat-App getrennt von der Pixelfed-App (eigene client_id + Einstellung)');
$app = oa_app_by_client($c1['client_id']);
$hp = (string)$db->query('SELECT homepage FROM oauth_apps WHERE client_id = ' . $db->quote($c1['client_id']))->fetchColumn();
t($app && $app['req_perm'] === 'chat.access' && (int)$app['user_id'] === 0 && !$app['public'] && $app['secret_hash'] === hash('sha256', $c1['secret']) && $app['redirects'] === [$red] && $hp === 'https://chat.site.test/',
    'Chat-App: vertraulich, Recht chat.access, genau eine Weiterleitung (Synapse-Rückruf), Startseite = Element Web');
t(oidc_first_party($app), 'Chat-App ist eigene Dienst-App (keine Zustimmungs-Seite)');
t(throws(fn() => oidc_matrix_client('http://matrix.site.test/_synapse/client/oidc/callback', 'https://chat.site.test/')), 'Weiterleitung nur https');
t(throws(fn() => oidc_matrix_client($red, 'javascript:alert(1)')) && throws(fn() => oidc_matrix_client($red, 'https://chat.site.test/pfad')), 'Startseite nur https://host/');
$c3 = oidc_matrix_client($red, 'https://chat.site.test/', true);
t(!$c3['created'] && $c3['secret'] !== $c1['secret'] && oa_app_by_client($c1['client_id'])['secret_hash'] === hash('sha256', $c3['secret']), '--rotate: neues Geheimnis, gleiche client_id');
$pxa = oa_app_by_client($px['client_id']);
t((string)$db->query('SELECT homepage FROM oauth_apps WHERE client_id = ' . $db->quote($px['client_id']))->fetchColumn() === 'https://pixel.site.test', 'andere Dienst-Apps: Startseite wie bisher (Host der Weiterleitung)');

// ---------- Anmeldung: nur mit chat.access, nie gesperrt/gebannt/abgelaufen ----------
$app = oa_app_by_client($c1['client_id']);
$uc = user_load($UC); $uo = user_load($UO);
t(oidc_user_allowed($app, $uc) && !oidc_user_allowed($app, $uo) && !oidc_user_allowed($app, null), 'Recht: nur chat.access (pixelfed/social reichen nicht)');
t(!oidc_user_allowed($app, user_load($UOFF)) && !oidc_user_allowed($app, user_load($UBAN)) && !oidc_user_allowed($app, user_load($UEXP)), 'gesperrt, gebannt, abgelaufen: keine Anmeldung');
t(!oidc_user_allowed($pxa, $uc), 'chat.access öffnet nicht Pixelfed');
$tok = oidc_id_token($app, $uc, ['s' => ['openid', 'profile'], 'n' => 'n1']);
$pl = json_decode((string)base64_decode(strtr(explode('.', $tok)[1], '-_', '+/')), true);
t(($pl['sub'] ?? '') === (string)$UC && ($pl['preferred_username'] ?? '') === $uc['username'] && !isset($pl['email']) && !isset($pl['is_admin']),
    'id_token: sub = Konto-Nummer (Kennung in Synapse), Name = GhostNode-Name, ohne E-Mail (Scope email wird nicht verlangt), keine Admin-Angaben');

// ---------- Liste für den Abgleich ----------
$subs = oidc_service_allowed_subs('matrix');
t(in_array((string)$UC, $subs, true) && !in_array((string)$UO, $subs, true) && !in_array((string)$UOFF, $subs, true) && !in_array((string)$UBAN, $subs, true) && !in_array((string)$UEXP, $subs, true),
    'Abgleich-Liste: nur chat.access, ohne gesperrte/gebannte/abgelaufene Konten');
$blk = oidc_service_blocked_subs();
t(in_array((string)$UOFF, $blk, true) && in_array((string)$UBAN, $blk, true) && in_array((string)$UEXP, $blk, true) && !in_array((string)$UC, $blk, true), 'Sofort-Sperrliste: gesperrt, gebannt, abgelaufen');
t(throws(fn() => oidc_service_allowed_subs('gibtsnicht')), 'unbekannter Dienst → Fehler');

// ---------- /.well-known/matrix/* ----------
t(mx_wellknown('client') === null && mx_wellknown('server') === null, 'ohne eingerichteten Homeserver: beide 404');
set_setting('matrix_host', 'matrix.site.test'); set_setting('matrix_federation', '0');
t(mx_wellknown('client') === ['m.homeserver' => ['base_url' => 'https://matrix.site.test'], 'io.element.voip' => ['disable_fallback_ice' => true]] && mx_wellknown('server') === null, 'Föderation aus (Standard): client zeigt auf matrix.<domain>, server = 404');
t(!str_contains(json_encode(mx_wellknown('client')), 'matrix.org') && !str_contains(json_encode(mx_wellknown('client')), 'jitsi'), '📞 .well-known: nie Rückfall auf turn.matrix.org (disable_fallback_ice), kein Jitsi');
set_setting('matrix_federation', '1');
t(mx_wellknown('server') === ['m.server' => 'matrix.site.test:443'], 'Föderation an: Delegation auf matrix.<domain>:443 (kein Port 8448)');
set_setting('matrix_host', 'evil.test/"><x'); t(mx_wellknown('client') === null, 'ungültiger Host in der Einstellung → 404');
set_setting('matrix_host', 'matrix.site.test'); set_setting('matrix_federation', '0');
t(mx_wellknown('irgendwas') === null, 'nur client/server');
$ht = (string)file_get_contents(__DIR__ . '/../../.htaccess');
t(str_contains($ht, 'RewriteRule ^\.well-known/matrix/(client|server)$ matrixwk.php?t=$1 [L]'), '.htaccess: /.well-known/matrix/(client|server) → matrixwk.php');
$wk = (string)file_get_contents(__DIR__ . '/../../matrixwk.php');
t(str_contains($wk, "Access-Control-Allow-Origin: *") && str_contains($wk, 'mx_wellknown($t)') && in_array('matrixwk.php', PAGE_IGNORE, true) && in_array('matrixwk.php', SITENAV_SKIP, true),
    'matrixwk.php: CORS für Browser-Clients, nicht im Seitenregister, ohne Menü');
t(mx_clean_url('https://Matrix.Site.Test') === 'https://matrix.site.test' && mx_clean_url('http://x.test') === '' && mx_clean_url('https://x.test/p') === '' && mx_clean_url('https://x.test:8448') === '' && mx_clean_url('https://u:p@x.test') === '',
    'mx_clean_url: nur https://host (kein Pfad, Port, Zugang)');

// ---------- Werkzeug ----------
$tool = __DIR__ . '/../matrix-oidc.php';
$tsrc = (string)file_get_contents($tool);
t(str_contains($tsrc, "PHP_SAPI !== 'cli'") && str_contains($tsrc, "'/_synapse/client/oidc/callback'") && str_contains($tsrc, "'gesperrt' => oidc_service_blocked_subs()") && str_contains($tsrc, "'panik' => oidc_site_panic()") && !preg_match('/echo[^;]*secret_hash/', $tsrc),
    'tools/matrix-oidc.php: nur Kommandozeile, Synapse-Rückruf, Sperrliste, Not-Aus, kein Hash in der Ausgabe');
$run = function (string $args) use ($tool): array { $out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' ' . $args . ' 2>&1', $out, $rc); return [$rc, implode("\n", $out)]; };
[$rc, $o] = $run('ensure --url=http://matrix.x.test --web=https://chat.x.test'); t($rc === 1 && str_contains($o, '--url'), 'Werkzeug: http-Adresse abgelehnt');
[$rc, $o] = $run('ensure --url=https://matrix.x.test'); t($rc === 1, 'Werkzeug: ohne --web abgelehnt');
[$rc, $o] = $run('ensure --url=https://matrix.x.test --web=https://chat.x.test --foederation=ja'); t($rc === 1 && str_contains($o, 'foederation'), 'Werkzeug: --foederation nur 0|1');
[$rc, $o] = $run(''); t($rc === 2 && str_contains($o, 'Aufruf'), 'Werkzeug: ohne Befehl → Aufruf-Hinweis, Exit 2');
$sso = (string)file_get_contents(__DIR__ . '/../sso-admin.php');
t(str_contains($sso, "'matrix' => 'GhostChat (Matrix)'"), 'sso-admin.php kennt den Dienst matrix (RootAdmin → Synapse-Admin, Recht chat.access)');

// ---------- Navigation „💬 Chat“ ----------
sitenav_service_urls(true);
t(sitenav_service_urls()['chat'] === 'https://chat.site.test/', 'Adresse von GhostChat aus der OIDC-App: https://chat.site.test/ (Element Web, nicht der Homeserver)');
$wc = user_load($UC); $wo = user_load($UO);
$main = fn(array $u) => array_column(sitenav_model($u)['main'], 'href', 'key');
t(sitenav_model($wc)['main'][1]['title'] === 'GhostChat' && ($main($wc)['@chat'] ?? '') === 'https://chat.site.test/' && !isset($main($wo)['@chat']) && array_keys($main($wc))[1] === '@chat', 'Leiste: „💬 GhostChat“ gleich nach dem Dashboard – nur mit chat.access');
t(!isset(array_column(sitenav_model(null)['main'], 'href', 'key')['@chat']), 'Gäste: kein Chat in der Leiste');
$items = fn(array $u) => array_merge(...array_map(fn($g) => $g[3], array_values(sitenav_model($u)['groups'])));
$mrow = array_values(array_filter(sitenav_model($wc)['main'], fn($i) => $i['key'] === '@chat'));
t($mrow && $mrow[0]['hide'] === 0 && SITENAV_SHORT['@chat'] !== '' && in_array('https://chat.site.test/', array_column(sitenav_model($wc)['search'], 'h'), true), 'Leiste: Chat wandert bei Platzmangel nie nach „Mehr“ (wie das Dashboard), in der Suche zu finden');
require_once __DIR__ . '/../../inc/admin/nav.php';
t(isset(array_column(admin_member_links($wc), 2, 1)['GhostChat']) && !isset(array_column(admin_member_links($wo), 2, 1)['GhostChat']), 'Mein Bereich: „💬 Chat“ nur mit Recht');
$idx = (string)file_get_contents(__DIR__ . '/../../index.php');
t(str_contains($idx, "(\$urls['chat'] ?? '')") && str_contains($idx, '<?php if ($chatUrl !== \'\'): ?>') && str_contains($idx, 'GhostChat öffnen →'), 'Landing: Link „GhostChat öffnen“ nur, wenn GhostChat eingerichtet ist (sonst „kommt bald“)');

// ---------- Admin-Karte ----------
$st = ['installed' => true, 'url' => 'https://matrix.site.test', 'web_url' => 'https://chat.site.test', 'server_name' => 'site.test', 'version' => 'v1.167.1', 'pinned' => 'v1.167.1',
    'element' => 'v1.12.38', 'element_pinned' => 'v1.12.38', 'sso' => true, 'federation' => false, 'federation_allow' => [], 'panik' => false, 'upload_mb' => 50,
    'users' => 1234, 'users_locked' => 2, 'rooms' => 17, 'sync_time' => time(), 'sync_over' => 0, 'updated' => time(),
    'services' => ['synapse' => true, 'db' => true, 'wache' => true, 'sync' => false]];
$admin = ['id' => 1, 'permissions' => ['system.manage', 'admin.access']];
$calls = [];
$btn = function (string $do, string $label, string $confirm = '', string $arg = '') use (&$calls) { $calls[] = $do; return '<form data-do="' . e($do) . '"><button>' . e($label) . '</button></form>'; };
$html = sv_matrix_card($st, $btn, $admin);
t(str_contains($html, 'class="panel sv-matrix sz-m"') && str_contains($html, 'chat.site.test') && str_contains($html, 'matrix.site.test') && str_contains($html, '@name:site.test') && str_contains($html, 'Synapse v1.167.1') && !str_contains($html, 'wartet auf'),
    'Admin-Karte: Adressen, Konten-Namen, Version, Größe sz-m (4-Spalten-Raster)');
t(str_contains($html, '1.234') && str_contains($html, '>17<') && str_contains($html, 'gesperrt: 2'), 'Admin-Karte: Konten, gesperrte, Räume');
t(substr_count($html, '● läuft') === 3 && substr_count($html, '● aus') === 1, 'Admin-Karte: Synapse, PostgreSQL, Wache laufen – Abgleich aus');
t($calls === ['matrix_update', 'matrix_backup'] && str_contains($html, 'data-do="matrix_update"'), 'Admin-Karte: Knöpfe Update/Backup nur über $btn');
t(!str_contains(sv_matrix_card($st, null, $admin), '<form'), 'Admin-Karte ohne $btn: nur Anzeige');
t(str_contains($html, 'aus (Standard') && str_contains($html, 'chat.access') && str_contains($html, 'Jugendfrei') && str_contains($html, 'GhostChat öffnen'), 'Admin-Karte: Föderation aus (Standard), Recht, Jugendschutz, Link');
t(str_contains(sv_matrix_card(['federation' => true, 'federation_allow' => ['a.org', 'b"><x.org']] + $st, null, $admin), 'nur: a.org') && !str_contains(sv_matrix_card(['federation' => true, 'federation_allow' => ['b"><x.org']] + $st, null, $admin), '"><x'),
    'Admin-Karte: Föderation an mit Erlaubt-Liste (ungültige Einträge nie ausgegeben)');
t(str_contains(sv_matrix_card(['panik' => true] + $st, null, $admin), 'Not-Aus – gesperrt'), 'Admin-Karte: Not-Aus sichtbar');
t(str_contains(sv_matrix_card(['sync_over' => 40] + $st, null, $admin), '40 Konten ohne Recht auf einmal'), 'Admin-Karte: Grenzüberschreitung beim Abgleich');
t(str_contains(sv_matrix_card(['pinned' => 'v1.168.0'] + $st, null, $admin), 'wartet auf „Update einspielen“'), 'Admin-Karte: neuer fester Stand wartet');
t(str_contains(sv_matrix_card(['users' => -1, 'rooms' => -1] + $st, null, $admin), 'Konten</span><b>?'), 'Admin-Karte: unbekannte Zahlen als „?“');
t(!preg_match('/gns_|syt_|secret|password/i', $html), 'Admin-Karte: keine Geheimnisse');
t(sv_matrix_card($st, $btn, ['id' => 2, 'permissions' => ['admin.access']]) === '' && sv_matrix_card($st, $btn, null) === '' && sv_matrix_card($st, $btn, ['preview' => 3] + $admin) === '', 'Admin-Karte: nur mit system.manage (nicht in „Ansicht als Rolle“)');
t(sv_matrix_card(null, $btn, $admin) === '' && sv_matrix_card(['installed' => false], $btn, $admin) === '', 'Admin-Karte: unsichtbar ohne GhostChat');
// 📞 Anrufe
$cOn = ['wanted' => true, 'one_to_one' => true, 'turn' => 'bereit', 'turn_host' => 'turn.site.test', 'turn_reachable' => true, 'turn_tls' => true, 'relay_only' => true, 'groups' => false];
$h1 = sv_matrix_card(['calls' => $cOn] + $st, null, $admin);
t(str_contains($h1, 'Anrufe 1:1</span><b class="sv-ok">an') && str_contains($h1, 'turn.site.test ● erreichbar') && str_contains($h1, 'auch TLS 5349') && str_contains($h1, 'Gruppenanrufe</span><b>aus'),
    'Admin-Karte: Anrufe 1:1 an, TURN erreichbar (TLS), Gruppen aus');
$h2 = sv_matrix_card(['calls' => ['turn_reachable' => false] + $cOn] + $st, null, $admin);
t(str_contains($h2, 'class="sv-bad">turn.site.test ● nicht erreichbar'), 'Admin-Karte: TURN nicht erreichbar rot');
$h3 = sv_matrix_card(['calls' => ['wanted' => true, 'one_to_one' => false, 'turn' => 'fehlt', 'turn_host' => '', 'turn_reachable' => null, 'groups' => false]] + $st, null, $admin);
t(str_contains($h3, 'aus – kein eigener TURN-Server') && !str_contains($h3, 'TURN-Server</span>'), 'Admin-Karte: ohne TURN aus (fail closed), keine TURN-Zeile');
$h4 = sv_matrix_card(['calls' => ['wanted' => false, 'one_to_one' => false, 'turn' => 'bereit', 'turn_host' => 'turn.site.test', 'turn_reachable' => true]] + $st, null, $admin);
t(str_contains($h4, 'aus (von Hand)') && str_contains($h4, 'ghostnode matrix anrufe an'), 'Admin-Karte: Anrufe von Hand aus');
$h5 = sv_matrix_card(['calls' => ['turn_host' => 'x"><script>'] + $cOn] + $st, null, $admin);
t(!str_contains($h5, 'script') && str_contains($h5, '● erreichbar'), 'Admin-Karte: ungültige TURN-Werte nie ausgegeben');
t(str_contains($html, 'Anrufe 1:1</span><b>–'), 'Admin-Karte: älterer Stand ohne Anruf-Angaben → „–“');
$bad = sv_matrix_card(['installed' => true, 'url' => 'javascript:alert(1)', 'web_url' => 'https://x.test/"><b>', 'version' => '1<b>', 'server_name' => '<i>'], null, $admin);
$bad = preg_replace('#<svg class="gn-ui".*?</svg>#', '', $bad);   // Bedien-Zeichen verweisen auf das eigene Sprite (href)
t(!str_contains($bad, 'href=') && !str_contains($bad, '1<b>') && !str_contains($bad, '<i>') && str_contains($bad, '>?<'), 'Admin-Karte: fremdes Schema nie als Link, ungültige Werte als „?“');
t(in_array($RC, array_column(sv_mx_access_roles(), 'id'), true), 'Rollen mit Zugang: die mit chat.access (+ Systemrolle)');
$tab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/matrix_card.php'") && str_contains($tab, "sv_matrix_card(\$s['matrix'] ?? null, \$btn, \$cu)") && str_contains($tab, 'isset(SV_MX_ACTIONS[$action])'),
    'Server-Bereich: Karte eingebunden, Aufträge matrix_update/matrix_backup bekannt');
$agent = (string)file_get_contents(__DIR__ . '/../../server/libexec/ghostnode-agent.py');
t(str_contains($agent, "'matrix_update': (['bash', ROOT_SCRIPT, 'matrix', 'update', '--yes']") && str_contains($agent, "'matrix_backup': (['bash', ROOT_SCRIPT, 'matrix', 'backup']") && str_contains($agent, "S + '/matrix.json'"),
    'Agent: feste Aufträge (ohne Argumente) und Stand matrix.json');
t(preg_match("/const SV_PLAIN = \\[([^\\]]*)\\]/", $tab, $m) === 1 && !str_contains($m[1], 'matrix') && preg_match("/^PLAIN = \\{([^}]*)\\}/m", $agent, $m2) === 1 && !str_contains($m2[1], 'matrix'),
    'GhostChat-Aufträge sind keine „einfachen“ Aufträge (Server-Code/Freigabe nötig)');

// ---------- Entfernen: nur die Chat-App ----------
t(oidc_matrix_client_remove() === true && oa_app_by_client($c1['client_id']) === null && setting('matrix_oidc_client', '') === '' && oa_app_by_client($px['client_id']) !== null, 'remove: Chat-App weg, Pixelfed-App bleibt');
sitenav_service_urls(true);
t(sitenav_service_urls()['chat'] === '' && !isset($main($wc)['@chat']), 'ohne App: kein „💬 Chat“ in der Navigation');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
