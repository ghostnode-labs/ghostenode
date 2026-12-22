<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die E-Mail-Regel der OIDC-Apps (oidc_email_claims): je Client id_token UND /oauth/userinfo, mit und ohne private Adresse,
 * mit und ohne gültige Postfach-Domain, Mailcow mit und ohne Postfach. Die private Adresse darf nur bei den Apps auftauchen, die
 * bewusst unverändert sind (pelican, mastodon, fremde Apps – nur im id_token). Nur Testdaten.
 *   php tools/tests/oidc_mail_test.php          (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/oidc_mail_test.php   (MySQL/MariaDB, Wegwerf-Datenbank)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnoml-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/roles.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require_once __DIR__ . '/../../inc/modules/inbox.php';
require_once __DIR__ . '/../../inc/modules/mailcow.php';
require_once __DIR__ . '/../../inc/modules/mailprog.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) {
    foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} }
    foreach (OIDC_SERVICE_APPS as $s) set_setting($s[1], '');
}
set_setting('discord_nsfw_off', ''); set_setting('inbox_domain', ''); set_setting('site_url', 'https://site.test');
require_once __DIR__ . '/../../inc/core/accounts.php';
acc_schema(); oidc_schema();

$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['OmlT' . bin2hex(random_bytes(3))]); $role = (int)$db->lastInsertId();
foreach (['panel.access', 'social.access', 'mail.webmail', 'mail.send', 'docs.access', 'cloud.access', 'pixelfed.access', 'darkroom.access', 'chat.access'] as $p)
    $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$role, $p]);
$mk = function (string $pre, string $mail) use ($db, $role): int {
    $id = auth_create($pre . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $role, 'Test ' . $pre);
    $db->prepare('UPDATE users SET email = ?, totp_secret = ? WHERE id = ?')->execute([$mail, 'JBSWY3DPEHPK3PXP', $id]);
    return $id;
};
$PRIV = 'geheim.privat@example.org';
$A = $mk('oa', $PRIV); $B = $mk('ob', '');

$cid = [];
foreach (array_keys(OIDC_SERVICE_APPS) as $svc) {
    $cid[$svc] = oidc_service_client($svc, 'https://' . $svc . '.site.test/cb')['client_id'];
}
$db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created) VALUES (?, ?, ?, ?, ?, ?, ?)')
    ->execute([$A, 'Fremd', 'gnc_00000000000000000000fe0d', 'x', json_encode(['https://fremd.test/cb']), 'https://fremd.test', time()]);
$cid['fremd'] = 'gnc_00000000000000000000fe0d';

$token = function (string $svc, int $uid) use ($cid): array {
    $t = oidc_id_token(oa_app_by_client($cid[$svc]), user_load($uid), ['s' => ['openid', 'profile', 'email'], 'n' => 'n']);
    return json_decode((string)base64_decode(strtr(explode('.', $t)[1], '-_', '+/')), true);
};
// /oauth/userinfo: dieselbe Kette wie in oauth.php (Zusätze für die App des Zugriffs-Tokens)
$info = function (string $svc, int $uid) use ($db, $cid): array {
    $db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$uid, 't', 'gno_test00', hash('sha256', bin2hex(random_bytes(8))), '', time()]);
    $kid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, (int)oa_app_by_client($cid[$svc])['id'], $kid, '', time()]);
    $key = ['id' => $kid, 'scopes' => []]; $u = user_load($uid); $dns = fn(string $d) => true;
    $i = ['sub' => (string)$uid];
    $i += mp_userinfo_extra($key, $u);
    $i = mcow_userinfo_extra($key, $u) + $i;
    $i = oidc_pixelfed_userinfo_extra($key, $u, $dns) + $i;
    $i = oidc_darkroom_userinfo_extra($key, $u, $dns) + $i;
    return oidc_ghostsozials_userinfo_extra($key, $u) + $i;
};
$chain = (string)file_get_contents(__DIR__ . '/../../oauth.php');
foreach (['mp_userinfo_extra', 'mcow_userinfo_extra', 'oidc_pixelfed_userinfo_extra', 'oidc_darkroom_userinfo_extra', 'oidc_ghostsozials_userinfo_extra'] as $f)
    t(str_contains($chain, $f . '($key, $user)'), 'oauth.php ruft ' . $f . ' auf (' . $engine . ')');

// ---------- Dienste ohne Bedarf an einer echten Adresse ----------
foreach (OIDC_INTERNAL_MAIL_APPS as $svc) foreach (['mit privater Adresse' => $A, 'ohne private Adresse' => $B] as $fall => $uid) {
    $tk = $token($svc, $uid);
    t(($tk['email'] ?? '') === 'u' . $uid . '@post.site.test' && ($tk['email_verified'] ?? null) === true, "$svc, $fall: id_token nur interne Adresse, email_verified");
    $i = $info($svc, $uid);
    t((!isset($i['email']) || ($i['email'] === $tk['email'] && ($i['email_verified'] ?? null) === true)) && !str_contains(json_encode($i), 'geheim.privat'), "$svc, $fall: userinfo gleich oder ohne E-Mail, nie privat");
}
foreach (['ghostsozials', 'pixelfed'] as $svc) t(($info($svc, $A)['email'] ?? '') === 'u' . $A . '@post.site.test', "$svc: userinfo liefert die interne Adresse");
t($token('pixelfed', $A)['email'] !== $token('pixelfed', $B)['email'], 'Adressen je Konto eindeutig');

// ---------- unverändert: pelican, mastodon, fremde App ----------
foreach (['pelican', 'mastodon', 'fremd'] as $svc) {
    $a = $token($svc, $A); $b = $token($svc, $B);
    t($a['email'] === $PRIV && !isset($a['email_verified']), "$svc: id_token wie bisher (eigene Adresse, ohne email_verified)");
    t($b['email'] === 'u' . $B . '@post.site.test' && !isset($b['email_verified']), "$svc: ohne eigene Adresse wie bisher die interne");
    t(!isset($info($svc, $A)['email']), "$svc: userinfo wie bisher ohne E-Mail");
}

// ---------- fremde Postfach-Adresse als „eigene“ E-Mail eingetragen (frei wählbares Feld) ----------
$C = $mk('oc', 'U' . $B . '@Post.Site.Test'); $D = $mk('od', 'u' . $B . '+x@post.site.test');
foreach (['pelican', 'mastodon', 'fremd'] as $svc) foreach ([$C, $D] as $x)
    t($token($svc, $x)['email'] === 'u' . $x . '@post.site.test', "$svc: Adresse der Postfach-Domain im Profil zählt nie – immer die interne Adresse des eigenen Kontos");
$E = $mk('oe', 'jemand@xpost.site.test');
t($token('fremd', $E)['email'] === 'jemand@xpost.site.test', 'andere Domain bleibt unverändert');

// ---------- Mailcow: nur die Postfach-Adresse ----------
$tk = $token('mailcow', $A);
t(!isset($tk['email']) && !isset($tk['email_verified']) && !isset($info('mailcow', $A)['email']), 'mailcow ohne Postfach: weder id_token noch userinfo mit E-Mail');
$db->prepare('INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (?, ?, 1, ?, ?)')->execute([$A, 'oa@mail.test', time(), time()]);
$tk = $token('mailcow', $A); $i = $info('mailcow', $A);
t(($tk['email'] ?? '') === 'oa@mail.test' && ($tk['email_verified'] ?? null) === true && ($i['email'] ?? '') === 'oa@mail.test', 'mailcow mit Postfach: beide die Postfach-Adresse');

t(!array_diff(['email', 'email_verified', 'picture', 'preferred_username'], oidc_discovery()['claims_supported']), 'Discovery nennt email und email_verified');

// ---------- ohne E-Mail-Scope, ohne gültige Domain, nur eigene Apps ----------
$t0 = oidc_id_token(oa_app_by_client($cid['pixelfed']), user_load($A), ['s' => ['openid'], 'n' => '']);
t(!str_contains((string)base64_decode(strtr(explode('.', $t0)[1], '-_', '+/')), 'email'), 'ohne Scope „email“ keine Angabe');
t(oidc_service_of(['user_id' => $A, 'client_id' => $cid['pixelfed']]) === '' && oidc_service_of(['user_id' => 0, 'client_id' => '']) === '', 'nur Apps ohne Besitzer-Konto zählen als Dienst-App');
set_setting('site_url', ''); $_SERVER['HTTP_HOST'] = '';
t(inbox_domain() === 'post.ghostnode.invalid' && !isset($token('pixelfed', $A)['email']) && !isset($token('ghostsozials', $A)['email']), 'ohne gültige Domain: keine E-Mail statt Ersatz- oder privater Adresse');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
