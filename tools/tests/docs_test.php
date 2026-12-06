<?php
/**
 * Tests für die Dokumente (CryptPad) auf der Webseite: Recht docs.access (einmalige Vorgabe für die Standardrolle), OIDC-App „docs“
 * (idempotent, exakte Weiterleitung /ssoauth, PKCE, nur mit Recht, gesperrte/gebannte Konten nie), Widget „📝 Dokumente“ (nur mit Recht,
 * nur Verweise), Leiste/„Mein Bereich“, Admin-Karte (nur system.manage, maskiert), Werkzeug tools/docs-oidc.php.
 * Nur Testdaten – kein echtes CryptPad, keine echten Konten.
 *   php tools/tests/docs_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/docs_test.php          (dieselben Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndocs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/core/widgets.php';
require __DIR__ . '/../../inc/modules/docs.php';
require __DIR__ . '/../../inc/admin/docs_card.php';
require_once __DIR__ . '/../../inc/admin/nav.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) {
    foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} }
    foreach (['pelican_oidc_client', 'mastodon_oidc_client', 'docs_oidc_client'] as $k) set_setting($k, '');
    set_setting(DOCS_SEED_SETTING, '0');
    $db->exec("DELETE FROM role_permissions WHERE permission = 'docs.access'");
}

// ---------- Recht ----------
t(isset(PERMISSIONS['docs.access']) && isset(ROLE_PERM_TITLES['docs.access']) && in_array('docs.access', role_permissions(1, true), true), 'Recht docs.access existiert (mit Kurztitel), Administratoren (Systemrolle) haben es (' . $engine . ')');
t(!preg_match('/18|nsfw|🔞/i', PERMISSIONS['docs.access'][0]), 'Recht docs.access hat nichts mit 18+ zu tun');
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['DocT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UD = auth_create('doc' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access']), 'Doku-Nutzerin');
$UP = auth_create('dpn' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['panel.access']), 'Nur Panel');
$UOFF = auth_create('dof' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access']), 'Gesperrt');
$UBAN = auth_create('dbn' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access']), 'Gebannt');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UOFF]);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$UBAN, time(), time()]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$UBAN, time()]);

// ---------- Vorgabe: Standardrolle bekommt docs.access genau einmal ----------
$def = roles_default_id();
$hasDef = function () use ($db, $def) { $s = $db->prepare("SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission = 'docs.access'"); $s->execute([$def]); $c = (int)$s->fetchColumn(); $s->closeCursor(); return $c; };
t($def > 0 && $hasDef() === 0, 'vorher: Standardrolle ohne docs.access');
t(docs_access_seed() === true && $hasDef() === 1 && setting(DOCS_SEED_SETTING, '') === '1', 'erste Einrichtung: Standardrolle („Mitglied“) bekommt docs.access');
$db->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission = 'docs.access'")->execute([$def]);
t(docs_access_seed() === false && $hasDef() === 0, 'weggenommen bleibt weggenommen (Vorgabe nur einmal, danach entscheidet die Rollen-Verwaltung)');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$def, 'docs.access']);
$MEM = auth_create('dmb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $def, 'Mitglied');
t(in_array('docs.access', user_load($MEM)['permissions'], true), 'neues Mitglied (Standardrolle) hat docs.access');

// ---------- Dokumente-App (idempotent, getrennt von Panel/Mastodon) ----------
$red = 'https://docs.site.test/ssoauth';
$pel = oidc_pelican_client('https://panel.site.test/auth/oauth/callback/ghostnode');
$c1 = oidc_docs_client($red);
$c2 = oidc_docs_client($red);
$cnt = (int)$db->query('SELECT COUNT(*) FROM oauth_apps WHERE name = ' . $db->quote(OIDC_DOCS_NAME))->fetchColumn();
t($c1['created'] && preg_match('/^gnc_[0-9a-f]{24}$/', $c1['client_id']) && preg_match('/^gns_[0-9a-f]{48}$/', $c1['secret']) && !$c2['created'] && $c2['secret'] === '' && $c2['client_id'] === $c1['client_id'] && $cnt === 1,
    'Dokumente-App: einmal angelegt, zweiter Lauf ohne neues Geheimnis');
t($c1['client_id'] !== $pel['client_id'] && setting('docs_oidc_client', '') === $c1['client_id'], 'Dokumente-App getrennt von der Panel-App (eigene client_id + Einstellung)');
$app = oa_app_by_client($c1['client_id']);
t($app && $app['req_perm'] === 'docs.access' && (int)$app['user_id'] === 0 && !$app['public'] && $app['secret_hash'] === hash('sha256', $c1['secret']) && $app['redirects'] === [$red],
    'Dokumente-App: vertraulich, Geheimnis nur als Hash, Recht docs.access, genau eine Weiterleitung');
t(oidc_first_party($app), 'Dokumente-App ist eigene Dienst-App (keine Zustimmungs-Seite)');
t(throws(fn() => oidc_docs_client('http://docs.site.test/ssoauth')), 'nur https');

// ---------- Anmeldung: nur mit docs.access, nie gesperrt/gebannt ----------
$ud = user_load($UD); $up = user_load($UP); $uoff = user_load($UOFF); $uban = user_load($UBAN); $umem = user_load($MEM);
t(oidc_user_allowed($app, $ud) && oidc_user_allowed($app, $umem) && !oidc_user_allowed($app, $up) && !oidc_user_allowed($app, null), 'Recht: nur docs.access (panel.access reicht nicht)');
t(!oidc_user_allowed($app, $uoff), 'gesperrtes Konto (active = 0): keine Anmeldung');
t(!oidc_user_allowed($app, $uban), 'gebanntes Konto: keine Anmeldung');
t(!oidc_user_allowed(oa_app_by_client($pel['client_id']), $ud), 'docs.access öffnet nicht das Gameserver-Panel');
set_setting('oidc_require_2fa', '1'); t(!oidc_user_allowed($app, ['totp_secret' => ''] + $ud), 'mit oidc_require_2fa=1: ohne Zwei-Faktor keine Anmeldung (wie beim Panel)'); set_setting('oidc_require_2fa', '0');

// SSO-Plugin cryptpad/sso 1.0.0: scope „openid profile“, PKCE S256 + nonce (use_pkce/use_nonce Standard true), Client-Geheimnis per HTTP Basic
$verifier = str_repeat('d', 64);
$chal = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$q = ['client_id' => $c1['client_id'], 'redirect_uri' => $red, 'response_type' => 'code', 'scope' => 'openid profile', 'state' => 'x1', 'nonce' => 'docs-n0nce', 'code_challenge' => $chal, 'code_challenge_method' => 'S256'];
$req = oa_check_request($q);
t($req[1] === [] && ($req[5]['s'] ?? null) === ['openid', 'profile'], 'authorize: OIDC mit openid + profile, keine API-Rechte');
foreach (['https://docs.site.test/ssoauth/', 'https://docs.site.test/ssoauth?x=1', 'https://docs.site.test/SSOAUTH', 'https://evil.test/ssoauth', 'https://docs-sandbox.site.test/ssoauth'] as $bad)
    t(throws(fn() => oa_check_request(['redirect_uri' => $bad] + $q)), 'authorize: Weiterleitung nur exakt – abgelehnt: ' . $bad);
$code = oa_issue_code($app, $UD, $req[1], $red, $req[4], $req[5]);
t(throws(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'code_verifier' => str_repeat('x', 64)], $c1['client_id'], $c1['secret'])), 'Token: falscher PKCE-Verifier abgelehnt');
$code = oa_issue_code($app, $UD, $req[1], $red, $req[4], $req[5]);
$tok = oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'code_verifier' => $verifier], $c1['client_id'], $c1['secret']);
[$h64, $p64] = explode('.', $tok['id_token'] ?? '..');
$hd = json_decode(b64ud($h64), true); $pl = json_decode(b64ud($p64), true);
t(($hd['alg'] ?? '') === 'RS256' && ($pl['iss'] ?? '') === 'https://site.test' && ($pl['aud'] ?? '') === $c1['client_id'] && ($pl['sub'] ?? '') === (string)$UD && ($pl['nonce'] ?? '') === 'docs-n0nce',
    'id_token: RS256 (sso.js id_token_alg), iss = Webseite, aud = Dokumente-App, sub = Konto-ID, nonce');
t(($pl['name'] ?? '') === 'Doku-Nutzerin' && !isset($pl['email']), 'id_token: Claim „name“ (sso.js username_claim) – ohne E-Mail, weil nicht angefragt');
$code = oa_issue_code($app, $UD, $req[1], $red, $req[4], $req[5]);
t(throws(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'code_verifier' => $verifier], $c1['client_id'], 'gns_' . str_repeat('0', 48))), 'Token: falsches Client-Geheimnis abgelehnt');
foreach ([[$UP, 'ohne docs.access'], [$UOFF, 'gesperrt'], [$UBAN, 'gebannt']] as [$uid, $why])
    t(throws(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => oa_issue_code($app, $uid, $req[1], $red, $req[4], $req[5]), 'redirect_uri' => $red, 'code_verifier' => $verifier], $c1['client_id'], $c1['secret'])),
        'Token: Konto ' . $why . ' bekommt keins');
$rot = oidc_docs_client($red, true);
t($rot['client_id'] === $c1['client_id'] && $rot['secret'] !== '' && $rot['secret'] !== $c1['secret'] && oa_app_by_client($c1['client_id'])['secret_hash'] === hash('sha256', $rot['secret']), '--rotate: neues Geheimnis, altes ungültig');

// ---------- Leiste + „Mein Bereich“ ----------
sitenav_service_urls(true);
t(sitenav_service_urls()['docs'] === 'https://docs.site.test/' && docs_url() === 'https://docs.site.test/', 'Adresse der Dokumente aus der OIDC-App: https://docs.site.test/');
$ud = user_load($UD); $up = user_load($UP);
$items = fn(array $u) => array_merge(...array_map(fn($g) => $g[3], array_values(sitenav_model($u)['groups'])));
$keys = fn(array $u) => array_column($items($u), 'href', 'key');
t(($keys($ud)['@docs'] ?? '') === 'https://docs.site.test/' && !isset($keys($up)['@docs']), 'Mehr ▾ → Apps: „📝 Dokumente“ nur mit docs.access');
t(!in_array('@docs', array_column(sitenav_model($ud)['main'], 'key'), true), 'kurze Leiste bleibt unverändert (Dokumente nur unter „Mehr“)');
t(isset(array_column(admin_member_links($ud), 2, 1)['Dokumente']) && !isset(array_column(admin_member_links($up), 2, 1)['Dokumente']), 'Mein Bereich: Dokumente nur mit Recht');

// ---------- Widget ----------
$wm = widgets_available()['docs'] ?? null;
t($wm && $wm['permission'] === 'docs.access' && $wm['login'] === true && $wm['size'] === 'm' && empty($wm['error']), 'Widget „📝 Dokumente“: Recht docs.access, nur angemeldet, Größe M');
t(!widget_allowed($wm), 'Widget: für Gäste unsichtbar');
t(docs_widget_html($up) === '' && docs_widget_html(null) === '', 'Widget: ohne docs.access kein Inhalt');
$w = docs_widget_html($ud);
t(str_contains($w, 'href="https://docs.site.test/pad/"') && str_contains($w, 'href="https://docs.site.test/kanban/"') && str_contains($w, 'href="https://docs.site.test/drive/"') && str_contains($w, 'Meine Dokumente'), 'Widget: Neu-Knöpfe + „Meine Dokumente“');
t(substr_count($w, 'target="_blank" rel="noopener noreferrer"') === substr_count($w, '<a '), 'Widget: alle Verweise im neuen Tab, ohne Referrer');
t(str_contains($w, 'Ende-zu-Ende-verschlüsselt') && str_contains($w, 'GhostNode kann sie nicht lesen'), 'Widget: Hinweis Ende-zu-Ende-Verschlüsselung');
t(!str_contains($w, '/sheet/') && !str_contains($w, '/presentation/'), 'Widget: ohne Office-Teil keine Tabellen/Präsentationen');
set_setting('docs_office', '1');
t(str_contains(docs_widget_html($ud), 'href="https://docs.site.test/sheet/"'), 'Widget: mit Office-Teil auch Tabellen');
t(!preg_match('/<script|onclick=|javascript:/i', $w) && !preg_match('/nsfw|18\+|🔞/i', $w), 'Widget: kein Skript, nichts 18+');
t(str_contains(docs_widget_html($ud, ''), 'ghostnode docs install') && !str_contains(docs_widget_html($ud, 'javascript:alert(1)//'), 'javascript:'), 'Widget: ohne Dienst Hinweis, fremde Adressen nie als Link');

// ---------- Admin-Karte ----------
$st = ['installed' => true, 'url' => 'https://docs.site.test', 'sandbox' => 'https://docs-sandbox.site.test', 'version' => '2026.10.2<script>', 'sso' => true, 'enforced' => true, 'office' => false,
    'quota_mb' => 500, 'upload_mb' => 50, 'admins' => 1, 'unit' => true, 'updated' => time()];
$admin = ['id' => 1, 'permissions' => ['system.manage', 'admin.access']];
$html = sv_docs_card($st, $admin);
t(str_contains($html, 'class="panel sv-docs sz-m"') && str_contains($html, 'docs.site.test') && str_contains($html, 'docs-sandbox.site.test') && str_contains($html, '2026.10.2&lt;script&gt;') && !str_contains($html, '<script'), 'Admin-Karte: Adressen, Version maskiert, Größe sz-m');
t(str_contains($html, '500 MB') && str_contains($html, '● läuft') && str_contains($html, 'nur GhostNode') && str_contains($html, 'Pflicht'), 'Admin-Karte: Speicher, Dienst, Anmeldung, CryptPad-Passwort');
t(str_contains($html, 'Systemrolle') && str_contains($html, 'docs.access') && str_contains($html, 'href="https://docs.site.test/admin/"'), 'Admin-Karte: wer Zugang hat (Rollen) + Link zur CryptPad-Verwaltung');
t(!preg_match('/<form|<button|name="action"/i', $html), 'Admin-Karte: nur Anzeige (Änderungen nur über ghostnode docs …)');
t(sv_docs_card($st, ['id' => 2, 'permissions' => ['admin.access']]) === '' && sv_docs_card($st, null) === '' && sv_docs_card($st, ['preview' => 3] + $admin) === '', 'Admin-Karte: nur mit system.manage (nicht in „Ansicht als Rolle“)');
t(sv_docs_card(null, $admin) === '' && sv_docs_card(['installed' => false], $admin) === '', 'Admin-Karte: unsichtbar ohne CryptPad');
$bad = sv_docs_card(['installed' => true, 'url' => 'javascript:alert(1)', 'sandbox' => 'https://x', 'quota_mb' => '5<b>'], $admin);
t(!str_contains($bad, 'href=') && !str_contains($bad, '5<b>') && !str_contains($bad, '5&lt;b') && str_contains($bad, '>?<'), 'Admin-Karte: fremdes Schema nie als Link, ungültige Werte als „?“');
$tab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/docs_card.php'") && str_contains($tab, "sv_docs_card(\$s['docs'] ?? null, current_user())") && str_contains($tab, "'ghostnode-docs' => 'Dokumente (CryptPad)'"), 'Server-Bereich: Karte + Dienst in der Liste');

// ---------- Werkzeug fürs Root-Script ----------
$tool = (string)file_get_contents(__DIR__ . '/../docs-oidc.php');
t(str_contains($tool, "PHP_SAPI !== 'cli'") && str_contains($tool, "'/ssoauth'") && !preg_match('/echo[^;]*secret_hash/', $tool), 'tools/docs-oidc.php: nur Kommandozeile, Weiterleitung /ssoauth, kein Hash in der Ausgabe');
$php = PHP_BINARY;
$out = []; exec(escapeshellarg($php) . ' ' . escapeshellarg(__DIR__ . '/../docs-oidc.php') . ' ensure --url=http://docs.x.test 2>&1', $out, $rc);
t($rc === 1 && str_contains(implode("\n", $out), '--url'), 'tools/docs-oidc.php: http-Adresse abgelehnt');

// ---------- Entfernen: nur die Dokumente-App ----------
t(oidc_docs_client_remove() === true && oa_app_by_client($c1['client_id']) === null && setting('docs_oidc_client', '') === '' && oa_app_by_client($pel['client_id']) !== null, 'remove: Dokumente-App weg, Panel-App bleibt');
sitenav_service_urls(true);
t(docs_url() === '' && !isset($keys($ud)['@docs']), 'nach remove: keine Verweise mehr');

$tsv = (string)file_get_contents(__DIR__ . '/../../assets/i18n/site.tsv');
t(str_contains($tsv, "Meine Dokumente\t") && str_contains($tsv, "Dokumente öffnen ↗\t"), 'Übersetzungen in site.tsv');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
