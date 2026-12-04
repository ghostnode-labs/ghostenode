<?php
/**
 * Tests für die optionale Mastodon-Anbindung: Recht social.access, OIDC-App „🐘 GhostNode-Mastodon“ (idempotent, getrennt von der
 * Panel-App), Anmeldung nur mit Recht + Zwei-Faktor, Entfernen widerruft nur die Mastodon-App, Admin-Karte (nur Anzeige, maskiert).
 * Nur Testdaten – kein echtes Mastodon, keine echten Konten.
 *   php tools/tests/mastodon_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/mastodon_test.php          (dieselben Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmst-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/admin/mastodon_card.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) { foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} } set_setting('pelican_oidc_client', ''); set_setting('mastodon_oidc_client', ''); }

// ---------- Recht ----------
t(isset(PERMISSIONS['social.access']) && in_array('social.access', role_permissions(1, true), true), 'Recht social.access existiert, Administratoren (Systemrolle) haben es (' . $engine . ')');
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MstT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$US = auth_create('mst' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['social.access']), 'Social-Nutzerin');
$UP = auth_create('mpn' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['panel.access']), 'Nur Panel');
$UN = auth_create('mno' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole([]), 'Ohne Recht');
foreach ([$US, $UP, $UN] as $uid) $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute(['JBSWY3DPEHPK3PXP', $uid]);

// ---------- Mastodon-App (idempotent, getrennt von der Panel-App) ----------
$red = 'https://social.site.test/auth/auth/openid_connect/callback';
$pel = oidc_pelican_client('https://panel.site.test/auth/oauth/callback/ghostnode');
$m1 = oidc_mastodon_client($red);
$m2 = oidc_mastodon_client($red);
$cnt = (int)$db->query('SELECT COUNT(*) FROM oauth_apps WHERE name = ' . $db->quote(OIDC_MASTODON_NAME))->fetchColumn();
t($m1['created'] && preg_match('/^gnc_[0-9a-f]{24}$/', $m1['client_id']) && preg_match('/^gns_[0-9a-f]{48}$/', $m1['secret']) && !$m2['created'] && $m2['secret'] === '' && $m2['client_id'] === $m1['client_id'] && $cnt === 1,
    'Mastodon-App: einmal angelegt, zweiter Lauf ohne neues Geheimnis');
t($m1['client_id'] !== $pel['client_id'] && setting('mastodon_oidc_client', '') === $m1['client_id'] && setting('pelican_oidc_client', '') === $pel['client_id'], 'Mastodon-App getrennt von der Panel-App (eigene client_id + Einstellung)');
$app = oa_app_by_client($m1['client_id']); $papp = oa_app_by_client($pel['client_id']);
t($app && $app['req_perm'] === 'social.access' && (int)$app['user_id'] === 0 && !$app['public'] && $app['secret_hash'] === hash('sha256', $m1['secret']) && $app['redirects'] === [$red], 'Mastodon-App: vertraulich, Geheimnis nur als Hash, Recht social.access, genau eine Weiterleitung');
t($papp && $papp['req_perm'] === 'panel.access', 'Panel-App behält panel.access (Umbau auf gemeinsame Funktion ohne Verhaltensänderung)');
t(throws(fn() => oidc_mastodon_client('http://social.site.test/cb')) && throws(fn() => oidc_service_client('gibtsnicht', $red)) && throws(fn() => oidc_service_client('mastodon', $red, false, 'gibts.nicht')), 'nur https, nur bekannte Dienste und Rechte');

// ---------- Anmeldung: nur mit social.access + Zwei-Faktor ----------
$us = user_load($US); $up = user_load($UP); $un = user_load($UN);
t(oidc_user_allowed($app, $us) && !oidc_user_allowed($app, $up) && !oidc_user_allowed($app, $un) && !oidc_user_allowed($app, null), 'Recht: nur social.access darf zu Mastodon (panel.access reicht nicht)');
t(oidc_user_allowed($app, ['totp_secret' => ''] + $us), 'ohne Zwei-Faktor erlaubt (Standard, Besitzerin 2026-11-30)');
set_setting('oidc_require_2fa', '1'); t(!oidc_user_allowed($app, ['totp_secret' => ''] + $us), 'mit oidc_require_2fa=1: ohne Zwei-Faktor keine Anmeldung'); set_setting('oidc_require_2fa', '0');
t(!oidc_user_allowed($papp, $us), 'social.access öffnet nicht das Gameserver-Panel');
$verifier = str_repeat('m', 60);
$chal = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$q = ['client_id' => $m1['client_id'], 'redirect_uri' => $red, 'response_type' => 'code', 'scope' => 'openid profile email', 'state' => 'st', 'nonce' => 'mst-n0nce', 'code_challenge' => $chal, 'code_challenge_method' => 'S256'];
$req = oa_check_request($q);
t($req[1] === [] && ($req[5]['s'] ?? null) === ['openid', 'profile', 'email'], 'authorize: OIDC (Scopes openid,profile,email wie OIDC_SCOPE in mastodon.env), keine API-Rechte');
t(throws(fn() => oa_check_request(['redirect_uri' => 'https://social.site.test/anders'] + $q)), 'authorize: fremde Weiterleitung abgelehnt');
$code = oa_issue_code($app, $US, $req[1], $red, $req[4], $req[5]);
// Mastodon (omniauth_openid_connect) schickt client_id/secret per HTTP Basic (OIDC_CLIENT_AUTH_METHOD Standard „basic“)
$tok = oa_token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $red, 'code_verifier' => $verifier], $m1['client_id'], $m1['secret']);
$pl = json_decode(b64ud(explode('.', $tok['id_token'] ?? '..')[1]), true);
t(($pl['iss'] ?? '') === 'https://site.test' && ($pl['aud'] ?? '') === $m1['client_id'] && ($pl['sub'] ?? '') === (string)$US && ($pl['nonce'] ?? '') === 'mst-n0nce' && ($pl['preferred_username'] ?? '') === $us['username'],
    'id_token: iss = OIDC_ISSUER, aud = Mastodon-App, sub = stabile Konto-ID (OIDC_UID_FIELD=sub), nonce');
t(($pl['email'] ?? '') === ((string)($us['email'] ?? '') !== '' ? $us['email'] : 'u' . $US . '@post.site.test'), 'id_token: ohne eigene E-Mail die interne Postfach-Adresse (Bestätigungsmail von Mastodon landet im 📬 Postfach)');
t(throws(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => oa_issue_code($app, $UP, $req[1], $red, $req[4], $req[5]), 'redirect_uri' => $red, 'code_verifier' => $verifier], $m1['client_id'], $m1['secret']), '/Recht/'),
    'Token: Konto ohne social.access bekommt keins');
t(throws(fn() => oa_token(['grant_type' => 'authorization_code', 'code' => oa_issue_code($app, $US, $req[1], $red, $req[4], $req[5]), 'redirect_uri' => $red, 'code_verifier' => $verifier], $pel['client_id'], $pel['secret'])),
    'Token: Code der Mastodon-App gilt nicht für die Panel-App');
$rot = oidc_mastodon_client($red, true);
t($rot['client_id'] === $m1['client_id'] && $rot['secret'] !== '' && $rot['secret'] !== $m1['secret'] && oa_app_by_client($m1['client_id'])['secret_hash'] === hash('sha256', $rot['secret']), '--rotate: neues Geheimnis, altes ungültig');

// ---------- Entfernen: nur die Mastodon-App ----------
t(oidc_mastodon_client_remove() === true && oa_app_by_client($m1['client_id']) === null && setting('mastodon_oidc_client', '') === '', 'remove: Mastodon-App + Einstellung weg');
$g = $db->prepare('SELECT COUNT(*) FROM oauth_grants WHERE app_id = ?'); $g->execute([(int)$app['id']]); $gc = (int)$g->fetchColumn(); $g->closeCursor();
t($gc === 0 && oa_app_by_client($pel['client_id']) !== null, 'remove: Anmeldungen widerrufen, Panel-App bleibt');
t(oidc_mastodon_client_remove() === false, 'remove: zweiter Lauf ohne Fehler');
$m3 = oidc_mastodon_client($red);
t($m3['created'] && $m3['client_id'] !== $m1['client_id'], 'nach remove: neue App mit neuer client_id');

// ---------- Root-Script-Werkzeug ----------
$tool = (string)file_get_contents(__DIR__ . '/../mastodon-oidc.php');
t(str_contains($tool, "PHP_SAPI !== 'cli'") && str_contains($tool, '/auth/auth/openid_connect/callback') && !preg_match('/echo[^;]*secret_hash/', $tool), 'tools/mastodon-oidc.php: nur Kommandozeile, Mastodon-Weiterleitung, kein Hash in der Ausgabe');

// ---------- Admin-Karte ----------
$st = ['installed' => true, 'url' => 'https://social.site.test', 'domain' => 'social.site.test', 'version' => 'v4.7.6<script>', 'registrations' => 'antrag', 'sso' => true, 'media_backup' => false,
    'updated' => time(), 'unit' => true, 'containers' => ['web' => true, 'streaming' => true, 'sidekiq' => false, 'db' => true, 'redis' => true]];
$html = sv_mastodon_card($st);
t(str_contains($html, 'href="https://social.site.test"') && str_contains($html, 'Mastodon öffnen') && str_contains($html, 'social.site.test') && !str_contains($html, '<script>') && str_contains($html, 'v4.7.6&lt;script&gt;'), 'Admin-Karte: Adresse, Version (maskiert), Link');
t(str_contains($html, 'mit Freigabe') && str_contains($html, 'social.access') && str_contains($html, 'ohne Medien'), 'Admin-Karte: Registrierung, Anmeldung mit GhostNode, Backup-Umfang');
t(substr_count($html, '● läuft') === 5 && substr_count($html, '● aus') === 1 && str_contains($html, 'Hintergrund (Sidekiq)'), 'Admin-Karte: Dienst + Container einzeln (läuft/aus)');
$main = explode('sv-mastodon-gate', $html)[0];   // 9.6: die zweite Karte (Rollen/Alter/Sperrliste) hat Einstellungen – die Haupt-Karte bleibt reine Anzeige
t(!preg_match('/<form|<button|method=|name="action"/i', $main) && str_contains($html, 'class="panel sv-mastodon sz-m"'), 'Admin-Karte: nur Anzeige (keine Aktionen), Kartengröße sz-m');
t(sv_mastodon_card(null) === '' && sv_mastodon_card(['installed' => false]) === '', 'Admin-Karte: unsichtbar ohne Mastodon');
$bad = sv_mastodon_card(['installed' => true, 'url' => 'javascript:alert(1)', 'domain' => '<b>x</b>', 'registrations' => 'irgendwas']);
t(!str_contains($bad, 'href=') && !str_contains($bad, '<b>x') && str_contains($bad, '>?<') && str_contains($bad, '>–<'), 'Admin-Karte: kein Link mit fremdem Schema, unbekannte Werte als „?“/„–“');
$tab = (string)file_get_contents(__DIR__ . '/../../inc/admin/server_tab.php');
t(str_contains($tab, "require_once __DIR__ . '/mastodon_card.php'") && str_contains($tab, "sv_mastodon_card(\$s['mastodon'] ?? null, \$btn") && str_contains($tab, "'ghostnode-mastodon' => 'Mastodon (Docker)'"), 'Server-Bereich: Karte neben dem Panel, Dienst in der Liste');
$tsv = (string)file_get_contents(__DIR__ . '/../../assets/i18n/site.tsv');
t(str_contains($tsv, "Mastodon öffnen ↗\t") && str_contains($tsv, "Anmeldung mit GhostNode\t"), 'Übersetzungen der Karte in site.tsv');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
