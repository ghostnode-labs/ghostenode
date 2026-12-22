<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 📸 Pixelfed auf der Webseite: Recht pixelfed.access (keine Vorgabe für Rollen, nur Systemrolle), OIDC-App „pixelfed“ (idempotent, genau
 * eine Weiterleitung /auth/oidc/callback, vertraulich, nur mit Recht, gesperrte/gebannte/abgelaufene Konten nie), userinfo-Zusatz (E-Mail nur für die
 * Pixelfed-App), Not-Aus-Stand für die Wache, Liste für den Abgleich, Admin-Karte „📸 Pixelfed“ (nur system.manage, Aufträge nur über $btn),
 * Navigation „📸 Bilder“, Werkzeug tools/pixelfed-oidc.php. Nur Testdaten – kein echtes Pixelfed, keine echten Konten.
 *   php tools/tests/pixelfed_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/pixelfed_test.php          (dieselben Tests gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpxf-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/roles.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/admin/pixelfed_card.php';
require_once __DIR__ . '/../../inc/core/sitenav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) {
    foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} }
    foreach (['pelican_oidc_client', 'mastodon_oidc_client', 'docs_oidc_client', 'nextcloud_oidc_client', 'pixelfed_oidc_client'] as $k) set_setting($k, '');
    $db->exec("DELETE FROM role_permissions WHERE permission = 'pixelfed.access'");
}
set_setting('discord_nsfw_off', '');

// ---------- Recht ----------
t(isset(PERMISSIONS['pixelfed.access']) && isset(ROLE_PERM_TITLES['pixelfed.access']) && in_array('pixelfed.access', role_permissions(1, true), true), 'Recht pixelfed.access existiert (mit Kurztitel), Administratoren (Systemrolle) haben es (' . $engine . ')');
t(!preg_match('/nsfw|🔞|18\+/i', PERMISSIONS['pixelfed.access'][0]) && str_contains(PERMISSIONS['pixelfed.access'][0], 'jugendfrei') && str_contains(PERMISSIONS['pixelfed.access'][0], 'nie mit Admin-Rechten'),
    'Recht pixelfed.access: jugendfrei, kein 18+-Bezug, Hinweis „nie Admin“');
t((int)$db->query("SELECT COUNT(*) FROM role_permissions WHERE permission = 'pixelfed.access'")->fetchColumn() === 0, 'konservativ: keine Rolle bekommt pixelfed.access von selbst (Besitzerin vergibt)');
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PxT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$RP = $mkrole(['pixelfed.access']);
$UP = auth_create('pxu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $RP, 'Bilder-Nutzerin');
$UO = auth_create('pxo' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['cloud.access', 'social.access', 'docs.access']), 'Nur andere Dienste');
$UOFF = auth_create('pxs' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['pixelfed.access']), 'Gesperrt');
$UBAN = auth_create('pxb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['pixelfed.access']), 'Gebannt');
$UEXP = auth_create('pxe' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $RP, 'Abgelaufen');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UOFF]);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$UBAN, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$UBAN, time()]);
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 3600), $UEXP]);

// ---------- Pixelfed-App (idempotent, getrennt von den anderen Diensten) ----------
$red = 'https://pixel.site.test/auth/oidc/callback';
$nc = oidc_nextcloud_client('https://cloud.site.test/apps/user_oidc/code');
$c1 = oidc_pixelfed_client($red);
$c2 = oidc_pixelfed_client($red);
$cnt = (int)$db->query('SELECT COUNT(*) FROM oauth_apps WHERE name = ' . $db->quote(OIDC_PIXELFED_NAME))->fetchColumn();
t($c1['created'] && preg_match('/^gnc_[0-9a-f]{24}$/', $c1['client_id']) && preg_match('/^gns_[0-9a-f]{48}$/', $c1['secret']) && !$c2['created'] && $c2['secret'] === '' && $c2['client_id'] === $c1['client_id'] && $cnt === 1,
    'Pixelfed-App: einmal angelegt, zweiter Lauf ohne neues Geheimnis');
t($c1['client_id'] !== $nc['client_id'] && setting('pixelfed_oidc_client', '') === $c1['client_id'], 'Pixelfed-App getrennt von der Nextcloud-App (eigene client_id + Einstellung)');
$app = oa_app_by_client($c1['client_id']);
t($app && $app['req_perm'] === 'pixelfed.access' && (int)$app['user_id'] === 0 && !$app['public'] && $app['secret_hash'] === hash('sha256', $c1['secret']) && $app['redirects'] === [$red],
    'Pixelfed-App: vertraulich, Geheimnis nur als Hash, Recht pixelfed.access, genau eine Weiterleitung /auth/oidc/callback');
t(oidc_first_party($app), 'Pixelfed-App ist eigene Dienst-App (keine Zustimmungs-Seite)');
t(throws(fn() => oidc_pixelfed_client('http://pixel.site.test/auth/oidc/callback')), 'nur https');
$c3 = oidc_pixelfed_client($red, true);
t(!$c3['created'] && preg_match('/^gns_[0-9a-f]{48}$/', $c3['secret']) && $c3['secret'] !== $c1['secret'] && oa_app_by_client($c1['client_id'])['secret_hash'] === hash('sha256', $c3['secret']), '--rotate: neues Geheimnis, gleiche client_id');
t(in_array('client_secret_post', oidc_discovery()['token_endpoint_auth_methods_supported'], true), 'Token-Endpunkt nimmt client_secret_post (so meldet sich Pixelfeds OAuth-Bibliothek an)');

// ---------- Anmeldung: nur mit pixelfed.access, nie gesperrt/gebannt/abgelaufen ----------
$app = oa_app_by_client($c1['client_id']);
$up = user_load($UP); $uo = user_load($UO);
t(oidc_user_allowed($app, $up) && !oidc_user_allowed($app, $uo) && !oidc_user_allowed($app, null), 'Recht: nur pixelfed.access (cloud/social/docs reichen nicht)');
t(!oidc_user_allowed($app, user_load($UOFF)), 'gesperrtes Konto (active = 0): keine Anmeldung');
t(!oidc_user_allowed($app, user_load($UBAN)), 'gebanntes Konto: keine Anmeldung');
t(!oidc_user_allowed($app, user_load($UEXP)), 'abgelaufenes Konto: keine Anmeldung');
t(!oidc_user_allowed(oa_app_by_client($nc['client_id']), $up), 'pixelfed.access öffnet nicht Nextcloud');
$tok = oidc_id_token($app, $up, ['s' => ['openid', 'profile', 'email'], 'n' => 'n1']);
$pl = json_decode((string)base64_decode(strtr(explode('.', $tok)[1], '-_', '+/')), true);
t(($pl['sub'] ?? '') === (string)$UP && ($pl['preferred_username'] ?? '') === $up['username'] && ($pl['aud'] ?? '') === $c1['client_id'] && !isset($pl['is_admin']) && !isset($pl['groups']),
    'id_token: sub = Konto-Nummer (Kennung in Pixelfed), Name = GhostNode-Name, keine Admin-/Gruppenangaben');

// ---------- userinfo: E-Mail nur für Tokens der Pixelfed-App ----------
$mkkey = function (int $uid, int $appId) use ($db): array {
    $db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$uid, 'test', 'gno_test00', hash('sha256', bin2hex(random_bytes(8))), '', time()]);
    $kid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $appId, $kid, '', time()]);
    return ['id' => $kid, 'scopes' => []];
};
$kp = $mkkey($UP, (int)$app['id']);
require_once __DIR__ . '/../../inc/modules/inbox.php';
$dnsJa = fn(string $d) => $d === inbox_domain(); $dnsNein = fn(string $d) => false;
$ex = oidc_pixelfed_userinfo_extra($kp, $up, $dnsJa);
t(($ex['email'] ?? '') === 'u' . $UP . '@' . inbox_domain() && ($ex['email_verified'] ?? null) === true, 'userinfo (Pixelfed-Token): immer u<ID>@<Postfach-Domain>, nie die private Adresse');
$src = ''; foreach (['oidc_pixelfed_userinfo_extra', 'oidc_pixelfed_email', 'oidc_internal_email'] as $fn) { $rf = new ReflectionFunction($fn); $src .= implode('', array_slice(file($rf->getFileName()), $rf->getStartLine() - 1, $rf->getEndLine() - $rf->getStartLine() + 1)); }
t(!str_contains($src, 'oidc_email('), 'userinfo: private E-Mail (oidc_email) geht nie an Pixelfed');
t(oidc_pixelfed_userinfo_extra($kp, $up, $dnsNein) === [], 'userinfo: Postfach-Domain ohne MX/A-Eintrag → keine E-Mail (Voraussetzung dokumentiert)');
t(oidc_pixelfed_email($UP, $dnsJa) === 'u' . $UP . '@' . inbox_domain() && oidc_pixelfed_email($UP, $dnsNein) === '', 'oidc_pixelfed_email: Domain des Mail-Systems (inbox_domain), nur mit DNS');
$kn = $mkkey($UP, (int)oa_app_by_client($nc['client_id'])['id']);
t(oidc_pixelfed_userinfo_extra($kn, $up, $dnsJa) === [], 'userinfo (Token einer anderen App): keine E-Mail');
$db->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission = 'pixelfed.access'")->execute([$RP]);
t(oidc_pixelfed_userinfo_extra($kp, user_load($UP), $dnsJa) === [], 'userinfo: Recht entzogen → keine E-Mail mehr (Pixelfed kann kein Konto anlegen)');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$RP, 'pixelfed.access']);
$ko = $mkkey($UOFF, (int)$app['id']);
t(oidc_pixelfed_userinfo_extra($ko, user_load($UOFF), $dnsJa) === [], 'userinfo: gesperrtes Konto → nichts');
$oa = (string)file_get_contents(__DIR__ . '/../../oauth.php');
t(str_contains($oa, "oidc_pixelfed_userinfo_extra(\$key, \$user) + \$info"), 'oauth.php: userinfo ruft den Pixelfed-Zusatz auf');

// ---------- Liste für den Abgleich ----------
$subs = oidc_pixelfed_allowed_subs();
t(in_array((string)$UP, $subs, true) && !in_array((string)$UO, $subs, true) && !in_array((string)$UOFF, $subs, true) && !in_array((string)$UBAN, $subs, true) && !in_array((string)$UEXP, $subs, true),
    'Abgleich-Liste: nur pixelfed.access, ohne gesperrte/gebannte/abgelaufene Konten');
t(count(array_filter($subs, fn($s) => !preg_match('/^[0-9]{1,12}$/', $s))) === 0, 'Abgleich-Liste: nur Konto-Nummern');
$blk = oidc_pixelfed_blocked_subs();
t(in_array((string)$UOFF, $blk, true) && in_array((string)$UBAN, $blk, true) && in_array((string)$UEXP, $blk, true) && !in_array((string)$UP, $blk, true) && !in_array((string)$UO, $blk, true),
    'Sofort-Sperrliste: gesperrte, gebannte, abgelaufene Konten (unabhängig vom Recht) – nicht die übrigen');
t(str_contains($tsrc ?? (string)file_get_contents(__DIR__ . '/../pixelfed-oidc.php'), "'gesperrt' => oidc_pixelfed_blocked_subs()"), 'tools/pixelfed-oidc.php liste: auch die Sofort-Sperrliste');

// ---------- Not-Aus (Panik) ----------
set_setting('discord_nsfw_off', '');
t(oidc_site_panic() === false, 'Not-Aus aus → Pixelfed bleibt erreichbar');
set_setting('discord_nsfw_off', '1');
t(oidc_site_panic() === true, 'Not-Aus an → Wache setzt Pixelfed in Wartung');
$tool = __DIR__ . '/../pixelfed-oidc.php';
$tsrc = (string)file_get_contents($tool);
t(str_contains($tsrc, "\$cmd === 'zustand'") && str_contains($tsrc, "'panik' => oidc_site_panic()"), 'tools/pixelfed-oidc.php zustand: liefert den Not-Aus der Webseite');
set_setting('discord_nsfw_off', '');

// ---------- Werkzeug ----------
t(str_contains($tsrc, "PHP_SAPI !== 'cli'") && str_contains($tsrc, "'/auth/oidc/callback'") && !preg_match('/echo[^;]*secret_hash/', $tsrc), 'tools/pixelfed-oidc.php: nur Kommandozeile, Weiterleitung /auth/oidc/callback, kein Hash in der Ausgabe');
$out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' ensure --url=http://pixel.x.test 2>&1', $out, $rc);
t($rc === 1 && str_contains(implode("\n", $out), '--url'), 'tools/pixelfed-oidc.php: http-Adresse abgelehnt');
$out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' ensure --url=https://pixel.x.test/pfad 2>&1', $out, $rc);
t($rc === 1, 'tools/pixelfed-oidc.php: Adresse mit Pfad abgelehnt');
$out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tool) . ' 2>&1', $out, $rc);
t($rc === 2 && str_contains(implode("\n", $out), 'Aufruf'), 'tools/pixelfed-oidc.php: ohne Befehl → Aufruf-Hinweis, Exit 2');

// ---------- Navigation „📸 Bilder“ ----------
sitenav_service_urls(true);
t(sitenav_service_urls()['pixel'] === 'https://pixel.site.test/', 'Adresse von Pixelfed aus der OIDC-App: https://pixel.site.test/');
$items = fn(array $u) => array_merge(...array_map(fn($g) => $g[3], array_values(sitenav_model($u)['groups'])));
$keys = fn(array $u) => array_column($items($u), 'href', 'key');
$wp = user_load($UP); $wo = user_load($UO);
t(($keys($wp)['@pixel'] ?? '') === 'https://pixel.site.test/' && !isset($keys($wo)['@pixel']), 'Mehr ▾ → Community: „📸 Bilder“ nur mit pixelfed.access');
t(!in_array('@pixel', array_column(sitenav_model($wp)['main'], 'key'), true), 'kurze Leiste bleibt unverändert (Bilder nur unter „Mehr“)');
require_once __DIR__ . '/../../inc/admin/nav.php';
t(isset(array_column(admin_member_links($wp), 2, 1)['Bilder']) && !isset(array_column(admin_member_links($wo), 2, 1)['Bilder']), 'Mein Bereich: „📸 Bilder“ nur mit Recht');

// ---------- Admin-Karte ----------
$st = ['installed' => true, 'url' => 'https://pixel.site.test', 'version' => 'v0.15.2', 'pinned' => 'v0.15.2', 'commit' => 'b19607f1315b', 'pinned_commit' => 'b19607f1315b', 'php' => '8.4',
    'sso' => true, 'federation' => true, 'upload_mb' => 50, 'panik' => false, 'down' => false, 'storage_bytes' => 3 * 1073741824, 'updated' => time(),
    'services' => ['horizon' => true, 'kv' => true, 'wache' => true, 'sync' => false]];
$admin = ['id' => 1, 'permissions' => ['system.manage', 'admin.access']];
$calls = [];
$btn = function (string $do, string $label, string $confirm = '', string $arg = '') use (&$calls) { $calls[] = $do; return '<form data-do="' . e($do) . '"><button>' . e($label) . '</button></form>'; };
$html = sv_pixelfed_card($st, $btn, $admin);
t(str_contains($html, 'class="panel sv-pixelfed sz-m"') && str_contains($html, '>pixel.site.test<') && str_contains($html, 'v0.15.2') && str_contains($html, 'b19607f1315b'), 'Admin-Karte: Adresse, Version + Commit, Größe sz-m (4-Spalten-Raster)');
t(str_contains($html, '3,0 GB') && str_contains($html, '50 MB je Datei') && str_contains($html, 'erreichbar'), 'Admin-Karte: Speicher, Upload-Grenze, Zustand');
t(substr_count($html, '● läuft') === 3 && substr_count($html, '● aus') === 1, 'Admin-Karte: Dienste (Horizon, Valkey, Wache läuft, Abgleich aus)');
t($calls === ['pixelfed_update', 'pixelfed_backup'] && str_contains($html, 'data-do="pixelfed_update"') && str_contains($html, 'data-do="pixelfed_backup"'), 'Admin-Karte: Knöpfe Update/Backup nur über $btn (Rechte prüft admin_server_view)');
t(!str_contains(sv_pixelfed_card($st, null, $admin), '<form'), 'Admin-Karte ohne $btn: nur Anzeige, kein Formular');
t(str_contains($html, 'pixelfed.access') && str_contains($html, 'Systemrolle') && str_contains($html, 'Jugendfrei'), 'Admin-Karte: Rollen mit Zugang, Jugendschutz-Hinweis');
t(!preg_match('/gns_|secret|passwort:|password/i', $html), 'Admin-Karte: keine Geheimnisse');
t(str_contains(sv_pixelfed_card(['panik' => true, 'down' => true] + $st, null, $admin), 'Not-Aus – gesperrt (nginx 503, PHP aus)'), 'Admin-Karte: Not-Aus sichtbar');
t(str_contains(sv_pixelfed_card(['rollback_failed' => true, 'down' => true] + $st, null, $admin), 'Rücknahme eines Updates gescheitert'), 'Admin-Karte: gescheiterte Rücknahme sichtbar');
t(str_contains(sv_pixelfed_card(['sync_over' => 40] + $st, null, $admin), '40 Konten ohne Recht auf einmal') && !str_contains($html, 'auf einmal'), 'Admin-Karte: Grenzüberschreitung beim Abgleich angezeigt');
t(str_contains(sv_pixelfed_card(['federation' => false] + $st, null, $admin), 'aus (Standard') && str_contains(sv_pixelfed_card(['federation' => true, 'iftas_domains' => 12] + $st, null, $admin), 'mit IFTAS-Sperrliste (12 Domains)'), 'Admin-Karte: Föderation Standard aus, an nur mit Sperrliste');
t(str_contains(sv_pixelfed_card(['pinned' => 'v0.16.0'] + $st, null, $admin), 'wartet auf „Update einspielen“'), 'Admin-Karte: neuer fester Stand wartet');
t(sv_pixelfed_card($st, $btn, ['id' => 2, 'permissions' => ['admin.access']]) === '' && sv_pixelfed_card($st, $btn, null) === '' && sv_pixelfed_card($st, $btn, ['preview' => 3] + $admin) === '', 'Admin-Karte: nur mit system.manage (nicht in „Ansicht als Rolle“)');
t(sv_pixelfed_card(null, $btn, $admin) === '' && sv_pixelfed_card(['installed' => false], $btn, $admin) === '', 'Admin-Karte: unsichtbar ohne Pixelfed');
$bad = sv_pixelfed_card(['installed' => true, 'url' => 'javascript:alert(1)', 'version' => '1<b>', 'commit' => '"><x', 'php' => '<i>'], null, $admin);
$bad = preg_replace('#<svg class="gn-ui".*?</svg>#', '', $bad);   // Bedien-Zeichen verweisen auf das eigene Sprite (href)
t(!str_contains($bad, 'href=') && !str_contains($bad, '1<b>') && !str_contains($bad, '1&lt;b') && !str_contains($bad, '"><x') && !str_contains($bad, '<i>') && str_contains($bad, '>?<'), 'Admin-Karte: fremdes Schema nie als Link, ungültige Werte als „?“');
$roleIds = array_column(sv_pxf_access_roles(), 'id');
t(in_array($RP, $roleIds, true) && !in_array((int)user_load($UO)['role_id'], $roleIds, true), 'Rollen mit Zugang: genau die mit pixelfed.access (+ Systemrolle)');
$tab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/pixelfed_card.php'") && str_contains($tab, "sv_pixelfed_card(\$s['pixelfed'] ?? null, \$btn, \$cu)") && str_contains($tab, 'isset(SV_PXF_ACTIONS[$action])'),
    'Server-Bereich: Karte eingebunden, Aufträge pixelfed_update/pixelfed_backup bekannt');
$agent = (string)file_get_contents(__DIR__ . '/../../server/libexec/ghostnode-agent.py');
t(str_contains($agent, "'pixelfed_update': (['bash', ROOT_SCRIPT, 'pixelfed', 'update', '--yes']") && str_contains($agent, "'pixelfed_backup': (['bash', ROOT_SCRIPT, 'pixelfed', 'backup']") && str_contains($agent, "S + '/pixelfed.json'"),
    'Agent: feste Aufträge (ohne Argumente) und Stand pixelfed.json');
t(preg_match("/const SV_PLAIN = \\[([^\\]]*)\\]/", $tab, $m) === 1 && !str_contains($m[1], 'pixelfed') && preg_match("/^PLAIN = \\{([^}]*)\\}/m", $agent, $m2) === 1 && !str_contains($m2[1], 'pixelfed'),
    'Pixelfed-Aufträge sind keine „einfachen“ Aufträge (normale Admins brauchen Server-Code/Freigabe – Webseite und Agent)');

// ---------- Entfernen: nur die Pixelfed-App ----------
t(oidc_pixelfed_client_remove() === true && oa_app_by_client($c1['client_id']) === null && setting('pixelfed_oidc_client', '') === '' && oa_app_by_client($nc['client_id']) !== null, 'remove: Pixelfed-App weg, Nextcloud-App bleibt');
t(oidc_pixelfed_client_remove() === false, 'remove zweimal: nichts mehr da');
sitenav_service_urls(true);
t(sitenav_service_urls()['pixel'] === '' && !isset($keys($wp)['@pixel']), 'ohne App: kein „📸 Bilder“ in der Navigation');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
