<?php
/**
 * Tests für die Mail-Programme (inc/modules/mailprog.php, mailauth.php, mailconfig.php, tools/mail-policy.php, tools/mailprog.php,
 * inc/modules/mailprog_view.php, oauth.php userinfo): App-Passwörter (erstellen, nur als Hash, prüfen, widerrufen, Grenze),
 * Anmeldung der Mail-Programme (Rechte je Dienst, nie das Webseiten-Passwort, Bremse, Protokoll), Helfer-Endpunkt (nur 127.0.0.1 +
 * Geheimnis), Webmail-Sitzungspasswort nur für die Dienst-App „roundcube“, Tagesgrenze über die Postfix-Policy, Listen für das
 * Root-Script, Autoconfig/Autodiscover/Apple-Profil (XML-Escaping, keine Passwörter), Karte im Postfach.
 * Nur Testdaten (Wegwerf-Ordner, Test-Konten, Mock-Server php -S) – kein Dovecot, kein Postfix, keine echten Konten.
 *   php tools/tests/mailprog_test.php                 (SQLite)
 *   php my.php tools/tests/mailprog_test.php          (gleiche Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('INBOX_SUPERUSERS_FILE', $tmp . '/superusers');
define('SV_SUPERUSERS_FILE', $tmp . '/sv-superusers');
define('MP_ENV_FILE', $tmp . '/mailprog.env');
$SECRET = bin2hex(random_bytes(24));
file_put_contents(MP_ENV_FILE, "MP_AUTH_SECRET='" . $SECRET . "'\nFREMD='x'\n");
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/postfach.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/modules/mailprog.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$root = dirname(__DIR__, 2);
$now = time();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };

// ---------- Migration 8 ----------
t(!array_diff(['user_id', 'kind', 'name', 'selector', 'pw_hash', 'created', 'expires', 'last_used', 'last_ip', 'last_service', 'revoked_at'], db_columns($db, 'mail_app_pw'))
    && !array_diff(['user_id', 'sent_at', 'rcpt_count'], db_columns($db, 'mail_submit_log')) && !array_diff(['k', 't'], db_columns($db, 'mail_auth_fail'))
    && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 8, 'Migration 8: mail_app_pw, mail_submit_log, mail_auth_fail (' . $engine . ')');
t(isset(PERMISSIONS['mail.webmail']) && isset(OIDC_SERVICE_APPS['roundcube']) && OIDC_SERVICE_APPS['roundcube'][2] === 'mail.webmail', 'Recht mail.webmail + Dienst-App „roundcube“');

// ---------- Konten ----------
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MP' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rNone = $mkrole([]); $rSend = $mkrole(['mail.send']); $rWeb = $mkrole(['mail.webmail']); $rBoth = $mkrole(['mail.send', 'mail.webmail']);
$sfx = bin2hex(random_bytes(2));
$SITEPW = 'Test-Passwort-123!';
$UA = auth_create('anna' . $sfx, $SITEPW, $rBoth, 'Anna <Ä> & "Test"');
$UB = auth_create('bert' . $sfx, $SITEPW, $rNone, 'Bert');
$UC = auth_create('cora' . $sfx, $SITEPW, $rWeb, 'Cora');
$UD = auth_create('dirk' . $sfx, $SITEPW, $rSend, 'Dirk');
$UADM = auth_create('chef' . $sfx, $SITEPW, 1, 'Chefin');
$old = date('Y-m-d H:i:s', $now - 30 * 86400);
$db->prepare('UPDATE users SET created_at = ? WHERE id IN (?, ?, ?, ?)')->execute([$old, $UA, $UB, $UC, $UD]);
$la = 'anna' . $sfx . '@example.org'; $lb = 'bert' . $sfx . '@example.org'; $lc = 'cora' . $sfx . '@example.org'; $ld = 'dirk' . $sfx . '@example.org';
set_setting('inbox_domain', 'post.example.org');
file_put_contents(INBOX_SUPERUSERS_FILE, '@chef' . $sfx . "\n");

// ---------- aus: nichts geht ----------
set_setting('mail_domain', 'example.org');
t(!mp_enabled() && mp_webmail_url() === '', 'Mail-Programme aus (Einstellung fehlt)');
$thrown = false; try { mp_pw_create(user_load($UA), 'x'); } catch (MailProgError $e) { $thrown = true; }
t($thrown && mp_auth($la, 'abcdefghabcdefghabcdefgh', 'imap')['ok'] === false, 'aus: kein App-Passwort, keine Anmeldung');
set_setting('mailprog_on', '1');
set_setting('mail_domain', '');
t(!mp_enabled(), 'ohne öffentlichen Mailserver bleiben die Mail-Programme aus');
set_setting('mail_domain', 'example.org');
t(mp_enabled() && mp_host() === 'mail.example.org', 'an: Servername mail.<domain>');

// ---------- App-Passwörter ----------
[$idA, $pwA] = mp_pw_create(user_load($UA), "  Mein <b>Handy</b>\n\x07 ");
$rowA = $db->query('SELECT * FROM mail_app_pw WHERE id = ' . (int)$idA)->fetch(PDO::FETCH_ASSOC);
t(strlen($pwA) === MP_APP_LEN && strspn($pwA, MP_APP_ALPHABET) === MP_APP_LEN, 'App-Passwort: 24 Zeichen aus dem eigenen Alphabet');
t($rowA['pw_hash'] !== $pwA && strpos((string)$rowA['pw_hash'], $pwA) === false && password_verify($pwA, (string)$rowA['pw_hash']) && $rowA['selector'] === substr($pwA, 0, 6), 'gespeichert nur als password_hash + Kennung (erste 6 Zeichen)');
t($rowA['name'] === 'Mein b Handy /b' && strpbrk((string)$rowA['name'], "<>\n\x07") === false, 'Name bereinigt (keine Steuerzeichen, kein < >)');
t(mp_pw_format('abcdefghijkmnpqrstuvwxyz') === 'abcd-efgh-ijkm-npqr-stuv-wxyz' && mp_pw_normalize(' ABCD-efgh ijkm-NPQR-stuv-wxyz ') === 'abcdefghijkmnpqrstuvwxyz', 'Anzeige in Vierergruppen, Eingabe mit Bindestrichen/Leerzeichen/Großbuchstaben');
$l = mp_pw_list($UA);
t(count($l) === 1 && !isset($l[0]['pw_hash']) && mp_pw_list($UB) === [], 'Liste: nur eigene, ohne Hash');
$auditN = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Postfach: App-Passwort erstellt'");
t($auditN >= 1 && (int)$one('SELECT COUNT(*) FROM audit_log WHERE detail LIKE ?', ['%' . $pwA . '%']) === 0, 'Protokoll: erstellt – ohne das Passwort');

// ---------- Anmeldung ----------
$r = mp_auth($la, $pwA, 'imap', '203.0.113.5', $now);
t($r['ok'] && $r['user'] === 'u' . $UA . '@' . MP_LMTP_DOMAIN && $r['uid'] === $UA, 'IMAP mit App-Passwort → Postfach u<ID>@mailbox.ghostnode.invalid');
t(mp_auth(strtoupper($la), mp_pw_format($pwA), 'pop3', '203.0.113.5', $now)['ok'] && mp_auth('u' . $UA . '@post.example.org', $pwA, 'sieve', '203.0.113.5', $now)['ok'], 'POP3/Filter, Adresse groß geschrieben, feste Adresse u<ID>@post, Passwort mit Bindestrichen');
$rowA2 = $db->query('SELECT * FROM mail_app_pw WHERE id = ' . (int)$idA)->fetch(PDO::FETCH_ASSOC);
t((int)$rowA2['last_used'] === $now && $rowA2['last_ip'] === '203.0.113.5' && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Mail-Programm: angemeldet' AND user_id = ?", [$UA]) >= 1, '„zuletzt benutzt“ + Protokoll bei neuem Gerät/Dienst');
t(!mp_auth($la, $SITEPW, 'imap', '203.0.113.6', $now)['ok'] && mp_auth($la, $SITEPW, 'imap', '203.0.113.6', $now)['why'] === 'kein App-Passwort', 'das Webseiten-Passwort wird nie angenommen');
t(!mp_auth($lb, $pwA, 'imap', '203.0.113.6', $now)['ok'], 'App-Passwort gilt nur für das eigene Konto');
t(!mp_auth($la, $pwA, 'doveadm', '', $now)['ok'] && !mp_auth($la, $pwA, '', '', $now)['ok'], 'unbekannter Dienst abgelehnt');
t(mp_login_uid('postmaster@example.org') === 0 && mp_login_uid('abuse@post.example.org') === 0 && mp_login_uid('anna' . $sfx . '+x@example.org') === 0
    && mp_login_uid('u' . $UA . '@' . MP_LMTP_DOMAIN) === 0 && mp_login_uid('anna' . $sfx) === 0 && mp_login_uid($la . "\n") === $UA && mp_login_uid("a\nb@example.org") === 0, 'Anmeldename: keine Sammeladresse, kein „+“, nicht der interne Name, nur volle Adresse');
[$idB, $pwB] = mp_pw_create(user_load($UB), 'Thunderbird');
t(mp_auth($lb, $pwB, 'imap', '', $now)['ok'] && !mp_auth($lb, $pwB, 'smtp', '', $now)['ok'], 'ohne mail.send: lesen ja (IMAP), senden nein (SMTP)');
[$idD, $pwD] = mp_pw_create(user_load($UD), '');
t(mp_auth($ld, $pwD, 'smtp', '', $now)['ok'] && mp_pw_list($UD)[0]['name'] === 'Mail-Programm', 'mit mail.send: SMTP erlaubt; leerer Name → „Mail-Programm“');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UD]);
t(!mp_auth($ld, $pwD, 'imap', '', $now)['ok'], 'gesperrtes Konto: keine Anmeldung');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$UD]);
$db->prepare('DELETE FROM mail_auth_fail')->execute();

// Umbenennung: alte Adresse (Alias) meldet weiter dasselbe Konto an
inbox_alias_on_rename($UB, 'bert' . $sfx, 'berta' . $sfx, $now);
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['berta' . $sfx, $UB]);
t(mp_auth($lb, $pwB, 'imap', '', $now)['user'] === 'u' . $UB . '@' . MP_LMTP_DOMAIN && mp_auth('berta' . $sfx . '@example.org', $pwB, 'imap', '', $now)['user'] === 'u' . $UB . '@' . MP_LMTP_DOMAIN, 'nach Umbenennung: alte und neue Adresse → dasselbe Postfach (ID-basiert)');

// widerrufen
t(!mp_pw_revoke($UB, $idA) && mp_pw_revoke($UA, $idA) && !mp_pw_revoke($UA, $idA), 'widerrufen: nur das eigene, nur einmal');
t(!mp_auth($la, $pwA, 'imap', '', $now)['ok'] && $one('SELECT pw_hash FROM mail_app_pw WHERE id = ?', [$idA]) === '' && mp_pw_list($UA) === [], 'widerrufen: Hash geleert, Anmeldung abgelehnt, nicht mehr in der Liste');
$db->prepare('DELETE FROM mail_auth_fail')->execute();

// Grenze
for ($i = 0; $i < MP_MAX_APP_PW; $i++) mp_pw_create(user_load($UA), 'Gerät ' . $i);
$thrown = false; try { mp_pw_create(user_load($UA), 'zu viel'); } catch (MailProgError $e) { $thrown = true; }
t($thrown && count(mp_pw_list($UA)) === MP_MAX_APP_PW, 'höchstens ' . MP_MAX_APP_PW . ' App-Passwörter je Konto');
t(mp_pw_revoke_all($UA) === MP_MAX_APP_PW && mp_pw_list($UA) === [], 'alle widerrufen');
$thrown = false; try { mp_pw_create(['id' => $UA, 'preview' => true], 'x'); } catch (MailProgError $e) { $thrown = true; }
t($thrown, 'nicht während „Ansicht als Rolle“');

// ---------- Bremse ----------
$bad = 'zzzzzzzzzzzzzzzzzzzzzzzz';
$audBefore = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Mail-Programm: Anmeldung abgelehnt' AND detail LIKE ?", ['%' . $lb . '%']);
for ($i = 0; $i < MP_FAIL_MAX_LOGIN; $i++) $last = mp_auth($lb, $bad, 'imap', '198.51.100.7', $now);
t($last['why'] === 'falsches Passwort' && mp_auth($lb, $pwB, 'imap', '198.51.100.7', $now)['why'] === 'bremse', 'nach ' . MP_FAIL_MAX_LOGIN . ' Fehlversuchen je Adresse von derselben IP: gebremst (auch das richtige Passwort)');
t(mp_auth($lb, $pwB, 'imap', '198.51.100.99', $now)['ok'], 'die Bremse sperrt niemanden aus: dieselbe Adresse von einer anderen IP (das echte Mail-Programm) geht weiter');
t(mp_auth($lb, $pwB, 'imap', '198.51.100.7', $now + MP_FAIL_WINDOW + 1)['ok'], 'nach 15 Minuten wieder frei');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Mail-Programm: Anmeldung abgelehnt' AND detail LIKE ?", ['%' . $lb . '%']) - $audBefore === 4, 'Protokoll: erste 3 Fehlversuche + die Sperre (kein Fluten)');
$db->prepare('DELETE FROM mail_auth_fail')->execute();
for ($i = 0; $i < MP_FAIL_MAX_IP; $i++) mp_auth('niemand' . $i . '@example.org', $bad, 'imap', '198.51.100.200', $now);
t(mp_auth($lb, $pwB, 'imap', '198.51.100.200', $now)['why'] === 'bremse' && mp_auth($lb, $pwB, 'imap', '198.51.100.201', $now)['ok'], 'nach ' . MP_FAIL_MAX_IP . ' Fehlversuchen je IP: diese IP gebremst, andere nicht');
$db->prepare('DELETE FROM mail_auth_fail')->execute();
for ($i = 0; $i < MP_FAIL_MAX_IP; $i++) mp_auth('niemand' . $i . '@example.org', $bad, 'imap', '2001:db8:1:2::' . dechex($i + 1), $now);
t(mp_auth($lb, $pwB, 'imap', '2001:db8:1:2:ffff::1', $now)['why'] === 'bremse' && mp_auth($lb, $pwB, 'imap', '2001:db8:1:3::1', $now)['ok'] && mp_ip_key('2001:db8:1:2::9') === '20010db800010002::/64' && mp_ip_key('203.0.113.5') === '203.0.113.5',
    'IPv6: gebremst wird das ganze /64-Netz (wechselnde Adressen eines Anschlusses helfen nicht)');
$db->prepare('DELETE FROM mail_auth_fail')->execute();
for ($i = 0; $i < MP_FAIL_MAX_IP + 5; $i++) mp_auth($lc, $bad, 'imap', '127.0.0.1', $now);
t(mp_auth($lc, mp_webmail_pw(user_load($UC), $now), 'imap', '127.0.0.1', $now)['ok'], 'Webmailer (127.0.0.1): Fehlversuche am Anmeldeformular sperren die laufende Webmail-Sitzung nicht aus');
t(mp_auth($lb, $pwB, 'imap', '127.0.0.1', $now)['why'] === 'App-Passwort nicht über den Webmailer' && mp_auth($lb, $pwB, 'imap', '::1', $now)['ok'] === false && mp_auth($lb, $pwB, 'imap', '203.0.113.5', $now)['ok'],
    'Herkunft: App-Passwort nicht von 127.0.0.1/::1 (kein Umgehen von mail.webmail über das Anmeldeformular des Webmailers)');
$db->prepare('DELETE FROM mail_auth_fail')->execute();

// ---------- Helfer-Geheimnis ----------
t(mp_helper_ok('127.0.0.1', $SECRET) && !mp_helper_ok('203.0.113.9', $SECRET) && !mp_helper_ok('127.0.0.1', '') && !mp_helper_ok('127.0.0.1', $SECRET . 'x') && !isset(mp_env()['FREMD']), 'Helfer: nur 127.0.0.1 + richtiges Geheimnis; fremde Zeilen der env-Datei ignoriert');

// ---------- Webmail-Sitzungspasswort ----------
$thrown = false; try { mp_webmail_pw(user_load($UB)); } catch (MailProgError $e) { $thrown = true; }
t($thrown, 'Webmail: ohne Recht mail.webmail kein Sitzungspasswort');
$wp = mp_webmail_pw(user_load($UC), $now);
$wrow = $db->query("SELECT * FROM mail_app_pw WHERE kind = 'webmail' AND user_id = " . (int)$UC . ' ORDER BY id DESC')->fetch(PDO::FETCH_ASSOC);
t((bool)preg_match('/^gnw[0-9a-f]{48}$/', $wp) && $wrow['pw_hash'] === 'sha256:' . hash('sha256', $wp) && (int)$wrow['expires'] === $now + MP_WEBMAIL_TTL, 'Webmail: Zufall 192 Bit, nur als SHA-256 gespeichert, 12 h gültig');
t(mp_auth($lc, $wp, 'imap', '127.0.0.1', $now)['ok'] && !mp_auth($lc, $wp, 'smtp', '127.0.0.1', $now)['ok'] && !mp_auth($la, $wp, 'imap', '127.0.0.1', $now)['ok'], 'Webmail: IMAP ja, SMTP nur mit mail.send, nie für ein anderes Konto');
t(!mp_auth($lc, $wp, 'imap', '127.0.0.1', $now + MP_WEBMAIL_TTL + 1)['ok'], 'Webmail: nach 12 h abgelaufen');
$db->prepare('DELETE FROM mail_auth_fail')->execute();
t(mp_auth($lc, $wp, 'imap', '203.0.113.5', $now)['why'] === 'Sitzungspasswort nur für den Webmailer' && mp_auth($lc, $wp, 'imap', '', $now)['ok'] === false, 'Herkunft: Webmail-Sitzungspasswort gilt nur von 127.0.0.1 (nicht für ein Mail-Programm von außen)');
$db->prepare('DELETE FROM mail_auth_fail')->execute();
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$rWeb, 'mail.webmail']);
t(mp_auth($lc, $wp, 'imap', '127.0.0.1', $now)['why'] === 'Recht mail.webmail fehlt', 'Webmail: Recht entzogen → sofort keine Verbindung mehr');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rWeb, 'mail.webmail']);
$db->prepare('DELETE FROM mail_auth_fail')->execute();
for ($i = 0; $i < MP_WEBMAIL_KEEP + 3; $i++) mp_webmail_pw(user_load($UC), $now + $i);
t((int)$one("SELECT COUNT(*) FROM mail_app_pw WHERE kind = 'webmail' AND user_id = ?", [$UC]) === MP_WEBMAIL_KEEP && mp_pw_list($UC) === [], 'Webmail: höchstens ' . MP_WEBMAIL_KEEP . ' Sitzungen je Konto, nicht in der App-Passwort-Liste');
t(mp_webmail_url() === '', 'Webmail-Link leer, solange kein Webmailer eingerichtet ist');
set_setting('webmail_url', 'https://mail.example.org');
t(mp_webmail_url() === 'https://mail.example.org/' && mp_client_config(user_load($UC))['webmail'] === 'https://mail.example.org/' && mp_client_config(user_load($UB))['webmail'] === '', 'Webmail-Link nur mit Recht mail.webmail');

// ---------- Dienst-App „roundcube“ + userinfo ----------
$app = oidc_service_client('roundcube', 'https://mail.example.org/index.php/login/oauth');
$appRow = oa_app_by_client($app['client_id']);
t($app['created'] && $appRow['req_perm'] === 'mail.webmail' && oidc_first_party($appRow) && oidc_expires_in($appRow) === MP_WEBMAIL_TTL && OIDC_WEBMAIL_TTL === MP_WEBMAIL_TTL, 'Dienst-App „roundcube“: Recht mail.webmail, eigene App (ohne Zustimmungs-Seite), expires_in 12 h');
$other = oidc_service_client('mastodon', 'https://social.example.org/auth/auth/openid_connect/callback');
t(oidc_expires_in(oa_app_by_client($other['client_id'])) === OIDC_TTL, 'andere Apps behalten expires_in 10 min');
$grant = function (int $uid, array $appRow) use ($db): array {
    $tok = 'gno_' . bin2hex(random_bytes(20));
    $db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$uid, 'T', substr($tok, 0, 10), hash('sha256', $tok), '', time()]);
    $kid = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, (int)$appRow['id'], $kid, '', time()]);
    return [$tok, ['id' => $kid, 'user_id' => $uid]];
};
[$tokRc, $keyRc] = $grant($UC, $appRow);
[$tokMs, $keyMs] = $grant($UC, oa_app_by_client($other['client_id']));
[$tokNoPerm, $keyNoPerm] = $grant($UB, $appRow);
$x = mp_userinfo_extra($keyRc, ['id' => $UC]);
t(($x['gn_mail_address'] ?? '') === $lc && (bool)preg_match('/^gnw[0-9a-f]{48}$/', $x['gn_mail_pw'] ?? '') && mp_auth($lc, $x['gn_mail_pw'], 'imap', '127.0.0.1')['ok'], 'userinfo für „roundcube“: Adresse + gültiges Sitzungspasswort');
t(mp_userinfo_extra($keyMs, ['id' => $UC]) === [] && mp_userinfo_extra($keyNoPerm, ['id' => $UB]) === [] && mp_userinfo_extra(['id' => 0], ['id' => $UC]) === [], 'userinfo: andere Apps und Konten ohne mail.webmail bekommen nichts');

// ---------- Tagesgrenze (Postfix-Policy) ----------
$pol = fn(int $uid, string $state = 'RCPT', ?int $t = null) => mp_policy(['request' => 'smtpd_access_policy', 'protocol_state' => $state, 'sasl_username' => 'u' . $uid . '@' . MP_LMTP_DOMAIN, 'recipient' => 'x@example.net'], $t ?? $now);
t($pol($UA) === 'DUNNO' && mp_submit_today($UA, $now) === 1 && mail_sent_today($UA, $now) === 1, 'Policy: Empfänger gezählt (gemeinsam mit dem Postfach)');
t($pol($UA, 'DATA') === 'DUNNO' && mp_submit_today($UA, $now) === 1, 'Policy: nur im Schritt RCPT gezählt');
t(strpos($pol($UB), 'REJECT 5.7.1') === 0 && mp_submit_today($UB, $now) === 0, 'Policy: ohne mail.send abgelehnt, nicht gezählt');
t(strpos(mp_policy(['request' => 'smtpd_access_policy', 'protocol_state' => 'RCPT', 'sasl_username' => ''], $now), 'REJECT') === 0
    && strpos(mp_policy(['request' => 'smtpd_access_policy', 'protocol_state' => 'RCPT', 'sasl_username' => $la], $now), 'REJECT') === 0, 'Policy: ohne/mit fremdem Anmeldenamen abgelehnt');
$db->prepare('INSERT INTO inbox_sent (user_id, from_addr, to_addrs, subject, body_text, sent_at, message_id, rcpt_count, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$UA, $la, 'x@example.net', 's', 'b', $now, 'm@x', MAIL_DAILY_CAP - 2, 'sent']);
t($pol($UA) === 'DUNNO' && strpos($pol($UA), 'REJECT 5.7.1 Tagesgrenze') === 0 && mail_sent_today($UA, $now) === MAIL_DAILY_CAP, 'Policy: Tagesgrenze ' . MAIL_DAILY_CAP . ' gilt für Postfach + SMTP zusammen');
t(!preg_match('/[^\x20-\x7e]/', $pol($UA) . $pol($UB)), 'Policy: Antworten nur ASCII');
t($pol($UA, 'RCPT', $now + 86401) === 'DUNNO', 'Policy: nach 24 Stunden wieder frei');
file_put_contents(SV_SUPERUSERS_FILE, '@chef' . $sfx . "\n");
$db->prepare('INSERT INTO inbox_sent (user_id, from_addr, to_addrs, subject, body_text, sent_at, message_id, rcpt_count, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$UADM, 'chef@example.org', 'x@example.net', 's', 'b', $now, 'root@x', MAIL_DAILY_CAP + 20, 'sent']);
t(mail_sent_today($UADM, $now) > MAIL_DAILY_CAP && $pol($UADM) === 'DUNNO', 'Policy: RootAdmin ohne Tagesgrenze');
file_put_contents(SV_SUPERUSERS_FILE, "\n");
t(strpos($pol($UADM), 'REJECT 5.7.1 Tagesgrenze') === 0, 'Policy: ohne RootAdmin-Eintrag gilt die Tagesgrenze auch für Administratoren-Rolle');

// Policy-Programm als eigener Prozess (wie von Postfix „spawn“ aufgerufen)
$pre = $tmp . '/prepend.php';
file_put_contents($pre, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("MP_ENV_FILE", ' . var_export(MP_ENV_FILE, true) . '); define("INBOX_SUPERUSERS_FILE", ' . var_export(INBOX_SUPERUSERS_FILE, true) . '); ' . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : ''));
$cli = function (array $args, string $in = '') use ($pre, $root): array {
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'auto_prepend_file=' . $pre, '-d', 'display_errors=stderr'], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $in); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
};
$reqD = "request=smtpd_access_policy\nprotocol_state=RCPT\nsasl_username=u$UD@" . MP_LMTP_DOMAIN . "\nrecipient=a@example.net\n\n";
$reqB = "request=smtpd_access_policy\nprotocol_state=RCPT\nsasl_username=u$UB@" . MP_LMTP_DOMAIN . "\n\n";
[$pc, $po] = $cli([$root . '/tools/mail-policy.php'], $reqD . $reqB . $reqD);
t($pc === 0 && (bool)preg_match('/^action=DUNNO\n\naction=REJECT 5\.7\.1 [^\n]+\n\naction=DUNNO\n\n$/', $po) && mp_submit_today($UD) === 2, 'tools/mail-policy.php: mehrere Anfragen je Verbindung, je eine Antwort + Leerzeile');

// ---------- Listen für das Root-Script ----------
$ex = mp_export($now);
t(in_array($la . ' ' . $UA . ' m', $ex, true) && in_array('u' . $UA . '@post.example.org ' . $UA . ' p', $ex, true) && !preg_grep('/^(postmaster|abuse|contact|info)@/', $ex) && !preg_grep('/ -\d/', $ex)
    && in_array($lb . ' ' . $UB . ' p', $ex, true) && in_array('u' . $UB . '@post.example.org ' . $UB . ' p', $ex, true) && in_array('berta' . $sfx . '@example.org ' . $UB . ' m', $ex, true),
    'Export: Hauptadresse (m, nach Umbenennung der neue Name), weitere persönliche (p: feste Adresse, alter Name als Alias); 📮 Team-Adressen nie (nur in der Webseite)');
$mains = []; foreach ($ex as $l) { [$ad, $ids, $k] = explode(' ', $l); if ($k === 'm') $mains[$ids] = ($mains[$ids] ?? 0) + 1; }
t($mains && max($mains) === 1, 'Export: je Konto genau eine Hauptadresse');
t(!array_filter($ex, fn($l) => !preg_match('/^[a-z0-9._-]{1,64}@[a-z0-9.-]{4,200} [0-9]+(,[0-9]+)* [mpr]$/', $l)), 'Export: jede Zeile im festen Format (keine Namen, keine Leerzeichen)');
[$ec, $eo] = $cli([$root . '/tools/mailprog.php', 'export']);
t($ec === 0 && in_array($la . ' ' . $UA . ' m', explode("\n", trim($eo)), true), 'tools/mailprog.php export');
[$sc, $so] = $cli([$root . '/tools/mailprog.php', 'status']);
t($sc === 0 && strpos($so, 'programme=an') !== false && !preg_match('/\$2y\$|sha256:/', $so), 'tools/mailprog.php status: ohne Hashes');
[$c1, $o1] = $cli([$root . '/tools/mailprog.php', 'set', '--programme=0', '--webmail=']);
[$c2] = $cli([$root . '/tools/mailprog.php', 'set', '--webmail=http://mail.example.org']);
[$c3] = $cli([$root . '/tools/mailprog.php', 'set', '--programme=2']);
[$c4, $o4] = $cli([$root . '/tools/mailprog.php', 'set', '--programme=1', '--webmail=https://mail.example.org']);
t($c1 === 0 && strpos($o1, 'mailprog_on=0') !== false && $c2 === 1 && $c3 === 1 && $c4 === 0 && strpos($o4, 'webmail_url=https://mail.example.org') !== false, 'tools/mailprog.php set: an/aus, Webmail-Adresse nur https ohne Pfad');
[$c5, $o5] = $cli([$root . '/tools/mailprog.php', 'oidc', 'ensure', '--url=https://mail.example.org']);
$j5 = json_decode($o5, true);
[$c6] = $cli([$root . '/tools/mailprog.php', 'oidc', 'ensure', '--url=https://mail.example.org/pfad']);
t($c5 === 0 && ($j5['client_id'] ?? '') === $app['client_id'] && ($j5['secret'] ?? 'x') === '' && $j5['created'] === false && $c6 === 1, 'tools/mailprog.php oidc ensure: idempotent, Geheimnis nur beim Anlegen/Rotieren');
[$c7, $o7] = $cli([$root . '/tools/mailprog.php', 'oidc', 'ensure', '--url=https://mail.example.org', '--rotate']);
t($c7 === 0 && (bool)preg_match('/^gns_[0-9a-f]{48}$/', json_decode($o7, true)['secret'] ?? ''), 'tools/mailprog.php oidc ensure --rotate: neues Geheimnis');

// ---------- Autoconfig / Autodiscover / Apple ----------
$xml = mp_autoconfig_xml('https://site.test/postfach.php?ordner=programme&x="<1>');
$sx = @simplexml_load_string($xml);
t($sx !== false && (string)$sx->emailProvider->incomingServer[0]->hostname === 'mail.example.org' && (string)$sx->emailProvider->incomingServer[0]->port === '993'
    && (string)$sx->emailProvider->incomingServer[1]['type'] === 'pop3' && (string)$sx->emailProvider->outgoingServer[1]->socketType === 'STARTTLS'
    && (string)$sx->emailProvider->documentation['url'] === 'https://site.test/postfach.php?ordner=programme&x="<1>' && strpos($xml, '%EMAILADDRESS%') !== false, 'Autoconfig: gültiges XML, Server/Ports, Sonderzeichen maskiert');
t(mp_autodiscover_email('<Autodiscover><Request><EMailAddress> ' . strtoupper($la) . ' </EMailAddress></Request></Autodiscover>') === $la
    && mp_autodiscover_email('<EMailAddress>eve@evil.test</EMailAddress>') === '' && mp_autodiscover_email('<EMailAddress>a"><x>@example.org</EMailAddress>') === ''
    && mp_autodiscover_email('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><EMailAddress>&e;</EMailAddress>') === '' && mp_autodiscover_email(str_repeat('a', 9000)) === '', 'Autodiscover: nur eigene Domains, keine Entitäten, Größe begrenzt');
$ad = mp_autodiscover_xml($la); $sa = @simplexml_load_string($ad);
t($sa !== false && substr_count($ad, '<LoginName>' . $la . '</LoginName>') === 3 && strpos($ad, '<Type>IMAP</Type><Server>mail.example.org</Server><Port>993</Port>') !== false && strpos(mp_autodiscover_xml(''), 'LoginName') === false, 'Autodiscover: gültiges XML, IMAP/POP3/SMTP, ohne Adresse kein LoginName');
$mc = mp_mobileconfig(user_load($UA)); $sm = @simplexml_load_string($mc);
t($sm !== false && strpos($mc, '<string>' . $la . '</string>') !== false && strpos($mc, 'Anna &lt;Ä&gt; &amp; &quot;Test&quot;') !== false
    && !preg_match('/<key>(Incoming|Outgoing)Password<\/key>/', $mc) && strpos($mc, $SITEPW) === false, 'Apple-Profil: gültiges plist, Name maskiert, kein Passwort-Feld');
t((bool)preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-5[0-9A-F]{3}-[89AB][0-9A-F]{3}-[0-9A-F]{12}$/', mp_uuid('x')) && mp_uuid('x') === mp_uuid('x') && mp_uuid('x') !== mp_uuid('y'), 'Apple-Profil: feste, gültige UUIDs');

// ---------- Karte im Postfach ----------
$render = function (int $uidX, ?string $appPw) { $uid = $uidX; $me = user_load($uidX); ob_start(); require __DIR__ . '/../../inc/modules/mailprog_view.php'; return ob_get_clean(); };
[$idC, $pwC] = mp_pw_create(user_load($UC), 'Tab<let>');
$html = $render($UC, mp_pw_format($pwC));
t(strpos($html, '📱 Mail-Programm einrichten') !== false && strpos($html, 'mail.example.org') !== false && strpos($html, e($lc)) !== false && strpos($html, 'Port 993') !== false && strpos($html, 'Port 995') !== false
    && strpos($html, 'Port 465') !== false && strpos($html, 'Port 587') !== false && substr_count($html, 'class="pf-card sz-m"') === 2, 'Karte: Server, Ports, Benutzername, zwei Karten sz-m');
t(strpos($html, mp_pw_format($pwC)) !== false && strpos($html, 'Tab let') !== false && strpos($html, 'Tab<let>') === false && strpos($html, '🌐 Webmail öffnen') !== false && strpos($html, 'value="apppw_revoke"') !== false && strpos($html, 'value="apppw_create"') !== false, 'Karte: neues Passwort einmal, Liste + Widerrufen, Webmail-Link (mail.webmail)');
$html2 = $render($UB, null);
t(strpos($html2, '🌐 Webmail öffnen') === false && strpos($html2, 'pf-mp-pw') === false && strpos($html2, 'Recht „mail.send“') !== false && strpos($html2, $pwB) === false && !preg_match('/\$2y\$/', $html2), 'Karte: ohne Rechte kein Webmail-Link, Hinweis zum Senden, nie ein altes Passwort oder Hash');
$pf = (string)file_get_contents($root . '/postfach.php');
t(strpos($pf, "case 'apppw_create': case 'apppw_revoke':") !== false && strpos($pf, 'unset($_SESSION[\'pf_apppw\'])') !== false && strpos($pf, "'programme', '📱 Mail-Programm'") !== false, 'postfach.php: Aktionen, Ordner „📱 Mail-Programm“, Passwort nur einmal aus der Sitzung');

// ---------- Endpunkte über einen Mock-Server (php -S) ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("MP_ENV_FILE", ' . var_export(MP_ENV_FILE, true) . '); define("INBOX_SUPERUSERS_FILE", ' . var_export(INBOX_SUPERUSERS_FILE, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (isset($_SERVER["HTTP_X_TEST_REMOTE"])) $_SERVER["REMOTE_ADDR"] = $_SERVER["HTTP_X_TEST_REMOTE"];'
    . ' foreach (["/mailauth.php", "/mailconfig.php", "/oauth.php"] as $f) if ($u === $f) { $_SERVER["SCRIPT_NAME"] = $f; require ltrim($f, "/"); exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$http = function (string $method, string $path, array $hdr = [], $body = null) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $hdr]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, $r];
};
set_setting('mailprog_on', '1');
$db->prepare('DELETE FROM mail_auth_fail')->execute();
$post = ['user' => $lc, 'pass' => $pwC, 'service' => 'imap', 'ip' => '203.0.113.77'];
[$h1, $b1] = $http('POST', '/mailauth.php', ['X-GN-Mail-Auth: ' . $SECRET], $post);
[$h2] = $http('POST', '/mailauth.php', ['X-GN-Mail-Auth: ' . $SECRET], ['pass' => 'falsch'] + $post);
[$h3] = $http('POST', '/mailauth.php', ['X-GN-Mail-Auth: falsch'], $post);
[$h4] = $http('POST', '/mailauth.php', [], $post);
[$h5] = $http('GET', '/mailauth.php?user=' . urlencode($lc) . '&pass=' . $pwC . '&service=imap', ['X-GN-Mail-Auth: ' . $SECRET]);
[$h6] = $http('POST', '/mailauth.php', ['X-GN-Mail-Auth: ' . $SECRET, 'X-Test-Remote: 203.0.113.1'], $post);
[$h7] = $http('POST', '/mailauth.php', ['X-GN-Mail-Auth: ' . $SECRET], ['ip' => ''] + $post);
[$h8] = $http('POST', '/mailauth.php', ['X-GN-Mail-Auth: ' . $SECRET], ['ip' => '127.0.0.1'] + $post);
t($h1 === 200 && $b1 === 'OK u' . $UC . '@' . MP_LMTP_DOMAIN . "\n", 'mailauth.php: richtiges Geheimnis + App-Passwort → „OK <Postfach>“');
t($h2 === 403 && $h3 === 404 && $h4 === 404 && $h5 === 404 && $h6 === 404, 'mailauth.php: falsches Passwort 403; falsches/fehlendes Geheimnis, GET, nicht vom Server selbst → 404');
t($h7 === 403 && $h8 === 403, 'mailauth.php: ohne Adresse des Mail-Programms oder App-Passwort von 127.0.0.1 → 403');
[$a1, $ab1] = $http('GET', '/mailconfig.php?t=thunderbird');
[$a2, $ab2] = $http('POST', '/mailconfig.php?t=outlook', ['Content-Type: text/xml'], '<Autodiscover><Request><EMailAddress>' . $lc . '</EMailAddress></Request></Autodiscover>');
[$a3] = $http('GET', '/mailconfig.php?t=apple');
[$a4] = $http('GET', '/mailconfig.php?t=unsinn');
t($a1 === 200 && strpos($ab1, '<hostname>mail.example.org</hostname>') !== false && $a2 === 200 && strpos($ab2, '<LoginName>' . $lc . '</LoginName>') !== false && in_array($a3, [302, 200], true) && $a4 === 404, 'mailconfig.php: Thunderbird + Outlook öffentlich (ohne Passwort), Apple nur angemeldet, sonst 404');
[$u1, $ub1] = $http('GET', '/oauth.php?r=userinfo', ['Authorization: Bearer ' . $tokRc]);
[$u2, $ub2] = $http('GET', '/oauth.php?r=userinfo', ['Authorization: Bearer ' . $tokMs]);
$ju1 = json_decode($ub1, true); $ju2 = json_decode($ub2, true);
t($u1 === 200 && ($ju1['gn_mail_address'] ?? '') === $lc && (bool)preg_match('/^gnw[0-9a-f]{48}$/', $ju1['gn_mail_pw'] ?? '') && $u2 === 200 && !isset($ju2['gn_mail_pw']) && !isset($ju2['gn_mail_address']) && ($ju2['sub'] ?? '') === (string)$UC, 'oauth.php userinfo: Zusatz nur für das Token der App „roundcube“');
set_setting('mailprog_on', '0');
[$z1] = $http('GET', '/mailconfig.php?t=thunderbird');
[$z2] = $http('POST', '/mailauth.php', ['X-GN-Mail-Auth: ' . $SECRET], $post);
t($z1 === 404 && $z2 === 403, 'Mail-Programme aus: Autoconfig 404, Anmeldung abgelehnt');
set_setting('mailprog_on', '1');
proc_terminate($proc);

// ---------- Aufräumen ----------
$db->prepare('INSERT INTO mail_auth_fail (k, t) VALUES (?, ?)')->execute(['alt', $now - 2 * 86400]);
$db->prepare('INSERT INTO mail_submit_log (user_id, sent_at, rcpt_count) VALUES (?, ?, 1)')->execute([$UA, $now - 8 * 86400]);
$db->prepare("INSERT INTO mail_app_pw (user_id, kind, name, selector, pw_hash, created, expires) VALUES (?, 'webmail', 'Webmail', 'x', 'sha256:x', ?, ?)")->execute([$UA, $now - 90000, $now - 100]);
mp_cleanup($now);
t((int)$one("SELECT COUNT(*) FROM mail_auth_fail WHERE k = 'alt'") === 0 && (int)$one('SELECT COUNT(*) FROM mail_submit_log WHERE sent_at < ?', [$now - 7 * 86400]) === 0
    && (int)$one("SELECT COUNT(*) FROM mail_app_pw WHERE kind = 'webmail' AND expires < ?", [$now]) === 0 && count(mp_pw_list($UC)) === 1, 'Aufräumen: alte Fehlversuche/Zähler/abgelaufene Webmail-Sitzungen weg, App-Passwörter bleiben');

// ---------- Quelltext-Regeln ----------
$src = (string)file_get_contents($root . '/inc/modules/mailprog.php') . (string)file_get_contents($root . '/mailauth.php');
t(strpos($src, 'auth_login(') === false && strpos($src, 'password_hash FROM users') === false && !preg_match('/users.*password/i', $src), 'Quelltext: das Webseiten-Passwort wird nirgends gelesen oder geprüft');
$ht = (string)file_get_contents($root . '/.htaccess');
t(strpos($ht, 'mailconfig.php?t=thunderbird') !== false && strpos($ht, 'mailconfig.php?t=outlook [NC,L]') !== false, '.htaccess: /.well-known/autoconfig/mail/config-v1.1.xml, /mail/config-v1.1.xml, /autodiscover/autodiscover.xml');

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
