<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: „🔑 Neues Passwort senden“ (inc/modules/pwlink.php, admin.php user_pw_link, passwort-neu.php).
 * Token (Zufall, nur SHA-256 gespeichert, 24 h, einmalig, an Konto + session_version gebunden, neuer Link widerruft alte), Rechte (users.manage,
 * Rangfolge, Besitzerin/RootAdmin nur durch die Besitzerin, eigenes Konto, Vorschau, gesperrt/abgelaufen/gebannt, Tagesgrenze), kein Zustellweg
 * (nur bestätigte E-Mail-Adressen), Zustellfehler, Einlösen (Richtlinie, Sitzungen beendet, 2FA bleibt), gleiche Meldung für alle ungültigen
 * Links, Bremse je IP, CSRF, Referrer-Policy, Token nie in Datenbank/Protokoll/Server-Log. Nur Attrappen (Mail-Haken), keine echten Konten.
 *   php tools/tests/pwlink_test.php                 (SQLite)
 *   php tools/ci/my.php tools/tests/pwlink_test.php (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnpwl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data/cache', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/pwlink.php';
require_once $root . '/inc/modules/inbox.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function errmsg(callable $f): string { try { $f(); } catch (Throwable $e) { return $e->getMessage(); } return ''; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "== pwlink ($engine)\n";
$db = site_db(); acc_schema();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$audits = fn(string $a) => (int)$one('SELECT COUNT(*) FROM audit_log WHERE action = ?', [$a]);

// ---------- Schema ----------
t(in_array('pw_links', db_tables($db), true), 'Migration: Tabelle pw_links angelegt');
t(in_array('email_verified', db_columns($db, 'users'), true), 'Migration: Spalte users.email_verified angelegt (additiv)');
t(in_array('passwort-neu.php', PAGE_IGNORE, true), 'passwort-neu.php erscheint nicht im Seitenmenü');

// ---------- Konten ----------
$PW = 'Test-Passwort-123!'; $sfx = bin2hex(random_bytes(3)); $SECRET = 'JBSWY3DPEHPK3PXP';
$owner = auth_account(); if (!$owner) { auth_create('pwown' . $sfx, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$O = (int)$owner['id'];
$A2 = auth_create('pwadm' . $sfx, $PW, 1, 'Zweit-Admin');
$A3 = auth_create('pwadn' . $sfx, $PW, 1, 'Dritt-Admin');
$mid = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied' AND is_system = 0 ORDER BY id LIMIT 1");
if (!$mid) { $db->prepare("INSERT INTO roles (name) VALUES (?)")->execute(['Mitglied' . $sfx]); $mid = (int)$db->lastInsertId(); }
$mk = function (string $name, string $email = '', int $ver = 0) use ($PW, $mid, $db) {
    $id = auth_create($name, $PW, $mid);
    $db->prepare('UPDATE users SET email = ?, email_verified = ? WHERE id = ?')->execute([$email, $ver, $id]);
    return $id;
};
$M = $mk('pwmem' . $sfx, 'mem' . $sfx . '@example.org', 1);    // bestätigte Adresse
$NV = $mk('pwnov' . $sfx, 'nov' . $sfx . '@example.org', 0);   // unbestätigte Adresse
$NE = $mk('pwnoe' . $sfx);                                      // gar keine Adresse
$S = $mk('pwsup' . $sfx, 'sup' . $sfx . '@example.org', 1);    // RootAdmin laut Server-Liste
$X = $mk('pwoff' . $sfx, 'off' . $sfx . '@example.org', 1);    // wird deaktiviert
$EX = $mk('pwexp' . $sfx, 'exp' . $sfx . '@example.org', 1);   // abgelaufen
$B = $mk('pwban' . $sfx, 'ban' . $sfx . '@example.org', 1);    // gebannt
$OM = $mk('pwrnk' . $sfx, 'rnk' . $sfx . '@example.org', 1);   // als „Mitglied“ ohne users.manage
$db->prepare('UPDATE users SET email = ?, email_verified = 1 WHERE id IN (?, ?)')->execute(['adm' . $sfx . '@example.org', $A3, $O]);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$X]);
$db->prepare("UPDATE users SET expires_at = '2020-01-01 00:00:00' WHERE id = ?")->execute([$EX]);
$now0 = time();
$db->prepare("INSERT INTO bans (user_id, label, category, reason, note, kind, start_at, end_at, perm_since, state, created_by, created_name, created, updated) VALUES (?, 'x', 'other', 'Testgrund', '', 'perm', ?, 0, ?, 'active', ?, 'test', ?, ?)")->execute([$B, $now0, $now0, $O, $now0, $now0]);
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$B, $now0]);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n@" . user_load($S)['username'] . "\n");
totp_enable($M, $SECRET);
$uO = user_load($O); $uA2 = user_load($A2); $uOM = user_load($OM);

// Mail-Attrappe (vorhandener Weg news_mail → $GLOBALS['__news_mail'])
$mails = [];
$GLOBALS['__news_mail'] = function ($to, $subj, $body, $hdr) use (&$mails) { $mails[] = ['to' => $to, 'subj' => $subj, 'body' => $body, 'hdr' => $hdr]; return true; };
$mailText = function (array $m): string {   // Klartext-Teil (base64) der multipart-Mail
    preg_match('/Content-Type: text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $m['body'], $x);
    return (string)base64_decode(preg_replace('/\s+/', '', $x[1] ?? ''));
};
$tokenOf = function (array $m) use ($mailText): string { return preg_match('/passwort-neu\.php#t=([A-Za-z0-9_-]{43})/', $mailText($m), $x) ? $x[1] : ''; };

// ---------- Token-Grundlagen ----------
$a = pwl_new_token(); $b = pwl_new_token();
t(pwl_token_ok($a) && strlen($a) === 43 && $a !== $b, 'Token: 32 Zufallsbytes (43 Zeichen base64url), jedes Mal anders');
t(strlen(base64_decode(strtr($a, '-_', '+/') . '=')) === 32, 'Token: genau 32 Byte Entropie');
t(pwl_hash($a) === hash('sha256', $a) && strlen(pwl_hash($a)) === 64, 'gespeichert wird nur SHA-256 (hex)');
t(!pwl_token_ok('abc') && !pwl_token_ok($a . 'x') && !pwl_token_ok(str_repeat('+', 43)), 'Token-Format streng geprüft');

// ---------- Rechte ----------
$why = fn(array $actor, int $uid) => pwl_send_why($actor, user_load($uid));
t($why($uA2, $M) === '', 'Admin → Mitglied: erlaubt');
t(str_contains($why($uOM, $M), 'Benutzer verwalten'), 'ohne Recht users.manage: abgelehnt');
t(str_contains($why($uA2, $A2), 'Mein Konto'), 'eigenes Konto: abgelehnt (Mein Konto)');
t($why($uA2, $O) !== '' && str_contains($why($uA2, $O), 'Besitzerin'), 'Konto der Besitzerin: niemand sonst');
t(str_contains($why($uA2, $A3), 'gleich hohe oder höhere'), 'Rangfolge: gleich hohe Rolle → abgelehnt');
t(pwl_protected(user_load($S)) && str_contains($why($uA2, $S), 'nur von der Besitzerin'), 'RootAdmin (Server-Liste): nur die Besitzerin');
t($why($uO, $S) === '' && $why($uO, $A3) === '', 'Besitzerin: darf RootAdmin und Admins');
t(str_contains($why($uA2 + ['preview' => 1], $M), 'Ansicht als Rolle'), '„Ansicht als Rolle“: abgelehnt');
t(str_contains($why($uA2, $X), 'Gesperrte'), 'deaktiviertes Konto: kein Versand');
t(str_contains($why($uA2, $EX), 'Gesperrte'), 'abgelaufenes Konto: kein Versand');
t(ban_user_banned($B) && str_contains($why($uA2, $B), 'Gesperrte'), 'gebanntes Konto: kein Versand');
$c0 = count($mails);
t(throws(fn() => pwl_send($uA2, $B), '/Gesperrte/') && count($mails) === $c0 && (int)$one('SELECT COUNT(*) FROM pw_links WHERE user_id = ?', [$B]) === 0, 'pwl_send: verweigert → nichts gesendet, kein Link angelegt');
t($audits('Passwort-Link verweigert') >= 1, 'Verweigerung im Protokoll');
// leere RootAdmin-Liste: Konten mit Systemrolle gelten als RootAdmin
file_put_contents(SV_SUPERUSERS_FILE, "# leer\n");
t(pwl_protected(user_load($A3)) && !pwl_protected(user_load($S)), 'ohne Server-Liste: Systemrollen geschützt');
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n@" . user_load($S)['username'] . "\n");

// ---------- Kanäle ----------
t(pwl_channels(user_load($M)) === ['email' => 'mem' . $sfx . '@example.org'], 'bestätigte E-Mail-Adresse = Zustellweg');
t(pwl_channels(user_load($NV)) === [] && pwl_channels(user_load($NE)) === [], 'unbestätigte oder fehlende Adresse = kein Zustellweg');
$db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(["evil@example.org\r\nBcc: x@example.org", $NE]);
$db->prepare('UPDATE users SET email_verified = 1 WHERE id = ?')->execute([$NE]);
t(pwl_channels(user_load($NE)) === [], 'Adresse mit Zeilenumbruch nie benutzt (Header-Injection)');
$db->prepare("UPDATE users SET email = '', email_verified = 0 WHERE id = ?")->execute([$NE]);
t(pwl_mask_email('mem@example.org') === 'm***@example.org', 'Admin sieht die Adresse nur maskiert');

// ---------- Kein Zustellweg ----------
$c0 = count($mails);
$r = pwl_send($uA2, $NV);
t(!empty($r['none']) && count($mails) === $c0 && (int)$one('SELECT COUNT(*) FROM pw_links WHERE user_id = ?', [$NV]) === 0, 'kein Zustellweg (nur Postfach): nichts gesendet, kein Link');
t((int)$one('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ?', [$NV]) === 0, 'kein Zustellweg: auch kein Postfach-Hinweis');
t($audits('Passwort-Link: kein Zustellweg') === 1, 'kein Zustellweg: protokolliert');

// ---------- Senden ----------
$notices = [];
$noticeHook = function (int $uid, string $s, string $txt) use (&$notices) { $notices[] = [$uid, $s, $txt]; return pwl_notice_default($uid, $s, $txt); };
$r = pwl_send($uA2, $M, null, $noticeHook);
$mail = end($mails); $tok1 = $tokenOf($mail);
t(($r['sent'] ?? []) === ['email', 'inbox'] && $mail['to'] === 'mem' . $sfx . '@example.org' && pwl_token_ok($tok1), 'gesendet: E-Mail an die bestätigte Adresse + Hinweis im Postfach');
t(str_contains($mailText($mail), 'https://') && str_contains($mailText($mail), '/passwort-neu.php#t='), 'Link mit Token im Fragment (#t=) – nie als GET-Parameter');
t(!str_contains(json_encode($r), $tok1) && str_contains(implode(' ', $r['to']), '***@example.org'), 'Rückgabe an den Admin ohne Token, Adresse maskiert');
$row = $db->query('SELECT * FROM pw_links WHERE user_id = ' . $M . ' ORDER BY id DESC')->fetch(PDO::FETCH_ASSOC);
t($row['token_hash'] === pwl_hash($tok1) && (int)$row['expires'] - (int)$row['created'] === 86400 && (int)$row['session_version'] === (int)user_load($M)['session_version'], 'DB: nur der Hash, 24 h gültig, an session_version gebunden');
$dump = '';
foreach (['pw_links', 'audit_log', 'inbox_mail', 'settings', 'event_log'] as $tb) if (in_array($tb, db_tables($db), true)) $dump .= json_encode($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC));
t($dump !== '' && !str_contains($dump, $tok1), 'Token steht nirgends in der Datenbank (Links, Protokoll, Postfach, Einstellungen)');
t(count($notices) === 1 && !str_contains($notices[0][2], $tok1) && !str_contains($notices[0][2], 'passwort-neu'), 'Postfach-Hinweis ohne Link');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Passwort-Link gesendet' AND detail LIKE ?", ['%E-Mail%']) === 1, 'Audit: „Passwort-Link gesendet … über Kanal E-Mail“');
t(pwl_lookup($tok1) !== null, 'frischer Link ist gültig');
// neuer Link macht alten ungültig
pwl_send($uA2, $M, null, fn() => true);
$tok2 = $tokenOf(end($mails));
t($tok2 !== $tok1 && pwl_lookup($tok1) === null && pwl_lookup($tok2) !== null, 'neuer Link widerruft den alten');

// Zustellfehler: Link sofort widerrufen, Admin bekommt Fehler
$GLOBALS['__news_mail'] = fn() => false;
$e = errmsg(fn() => pwl_send($uA2, $M, null, fn() => true));
t(str_contains($e, 'nicht zugestellt') && pwl_lookup($tok2) === null && (int)$one('SELECT COUNT(*) FROM pw_links WHERE user_id = ? AND used_at = 0 AND revoked = 0', [$M]) === 0, 'Mailserver lehnt ab: Fehler, kein offener Link bleibt');
$GLOBALS['__news_mail'] = function ($to, $subj, $body, $hdr) use (&$mails) { $mails[] = ['to' => $to, 'subj' => $subj, 'body' => $body, 'hdr' => $hdr]; return true; };

// Tagesgrenze
$e = '';
for ($i = 0; $i < 8 && $e === ''; $i++) $e = errmsg(fn() => pwl_send($uA2, $M, null, fn() => true));
t(str_contains($e, 'heute schon'), 'höchstens ' . PWL_DAY_MAX . ' Links je Konto in 24 Stunden');
$db->prepare('UPDATE pw_links SET created = created - 90000 WHERE user_id = ?')->execute([$M]);   // einen Tag zurückdatieren (Gültigkeit bleibt)

// ---------- Ablauf / Einmaligkeit / Bindung ----------
pwl_send($uA2, $M, null, fn() => true); $tok3 = $tokenOf(end($mails));
$GLOBALS['__pwl_now'] = time() + 86401;
t(pwl_lookup($tok3) === null, 'nach 24 Stunden abgelaufen');
unset($GLOBALS['__pwl_now']);
t(pwl_lookup($tok3) !== null, 'vor Ablauf gültig');
user_bump_sessions($M);
t(pwl_lookup($tok3) === null, 'an session_version gebunden: nach Abmelden aller Sitzungen ungültig');

// ---------- Einlösen ----------
pwl_send($uA2, $M, null, fn() => true); $tok4 = $tokenOf(end($mails));
$db->prepare("INSERT INTO user_sessions (id, user_id, ip, agent, remember) VALUES (?, ?, '203.0.113.9', 'test', 0)")->execute(['s' . $sfx, $M]);
$hashBefore = (string)$one('SELECT password_hash FROM users WHERE id = ?', [$M]);
$svBefore = (int)$one('SELECT session_version FROM users WHERE id = ?', [$M]);
$db->prepare('UPDATE users SET must_change_pw = 1 WHERE id = ?')->execute([$M]);
t(str_contains(errmsg(fn() => pwl_redeem($tok4, 'kurz', 'kurz')), 'mindestens'), 'Passwort-Richtlinie gilt');
t(str_contains(errmsg(fn() => pwl_redeem($tok4, 'Anderes-Passwort-77!', 'Anderes-Passwort-78!')), 'stimmen nicht'), 'Wiederholung muss passen');
t(str_contains(errmsg(fn() => pwl_redeem($tok4, $PW, $PW)), 'unterscheiden'), 'bisheriges Passwort nicht erneut');
t(pwl_lookup($tok4) !== null, 'Richtlinien-Fehler verbraucht den Link nicht');
$NEWPW = 'Neu-Passwort-' . $sfx . '!';
for ($i = 0; $i < 10; $i++) auth_2fa_fail($M);
$u = pwl_redeem($tok4, $NEWPW, $NEWPW);
t(auth_2fa_row('f2u:' . $M)[0] === 0, 'neues Passwort leert auch den Konto-Zähler des zweiten Faktors');
$fresh = user_load($M);
t(password_verify($NEWPW, (string)$one('SELECT password_hash FROM users WHERE id = ?', [$M])) && $hashBefore !== (string)$one('SELECT password_hash FROM users WHERE id = ?', [$M]), 'neues Passwort gesetzt');
t((int)$fresh['session_version'] === $svBefore + 1 && (int)$one('SELECT COUNT(*) FROM user_sessions WHERE user_id = ?', [$M]) === 0, 'alle Sitzungen beendet (session_version + 1, Sitzungen gelöscht)');
t((string)$fresh['totp_secret'] !== '' && (int)$fresh['must_change_pw'] === 0 && (int)$fresh['pw_set'] === 1, '2FA bleibt unverändert; „muss ändern“ erledigt');
t(sec_required($fresh) >= 1, 'nächster Login verlangt weiterhin den zweiten Faktor');
t($audits('Passwort über Einmal-Link neu gesetzt') === 1, 'Einlösen protokolliert');
$e1 = errmsg(fn() => pwl_redeem($tok4, 'Noch-Ein-Passwort-9!', 'Noch-Ein-Passwort-9!'));
t($e1 === PWL_BAD_LINK, 'einmal nutzbar: zweites Einlösen abgelehnt');

// ---------- keine Konto-Aufzählung ----------
pwl_send($uA2, $M, null, fn() => true); $tok5 = $tokenOf(end($mails));
$GLOBALS['__pwl_now'] = time() + 90000; $eExp = errmsg(fn() => pwl_redeem($tok5, 'Noch-Ein-Passwort-9!', 'Noch-Ein-Passwort-9!')); unset($GLOBALS['__pwl_now']);
$eUnknown = errmsg(fn() => pwl_redeem(pwl_new_token(), 'Noch-Ein-Passwort-9!', 'Noch-Ein-Passwort-9!'));
$eFormat = errmsg(fn() => pwl_redeem('kaputt', 'Noch-Ein-Passwort-9!', 'Noch-Ein-Passwort-9!'));
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$M]);
$eOff = errmsg(fn() => pwl_redeem($tok5, 'Noch-Ein-Passwort-9!', 'Noch-Ein-Passwort-9!'));
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$M]);
t($eExp === PWL_BAD_LINK && $eUnknown === PWL_BAD_LINK && $eFormat === PWL_BAD_LINK && $eOff === PWL_BAD_LINK && $e1 === PWL_BAD_LINK, 'abgelaufen/unbekannt/kaputt/benutzt/gesperrt: immer dieselbe Meldung');
t(!preg_match('/pw(mem|adm)|@example/', $eUnknown . $eExp), 'Meldung verrät kein Konto');

// ---------- Bremse je IP ----------
$db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([pwl_rate_key()]);
for ($i = 0; $i < PWL_FAIL_FREE; $i++) errmsg(fn() => pwl_redeem(pwl_new_token(), 'x', 'x'));
t(str_contains(errmsg(fn() => pwl_redeem($tok5, 'Noch-Ein-Passwort-9!', 'Noch-Ein-Passwort-9!')), 'Zu viele'), 'nach ' . PWL_FAIL_FREE . ' Fehlversuchen: Bremse (auch für gültige Links)');
$GLOBALS['__pwl_now'] = time() + PWL_FAIL_WINDOW + 5; t(pwl_rate_wait() === 0, 'Bremse endet nach dem Zeitfenster'); unset($GLOBALS['__pwl_now']);
$db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([pwl_rate_key()]);

// ---------- E-Mail-Bestätigung über Discord ----------
t(!acc_mark_email_verified($NV, ['email' => 'nov' . $sfx . '@example.org', 'verified' => false]), 'Discord ohne „verified“: Adresse bleibt unbestätigt');
t(!acc_mark_email_verified($NV, ['email' => 'andere' . $sfx . '@example.org', 'verified' => true]), 'Discord mit anderer Adresse: bleibt unbestätigt');
t(acc_mark_email_verified($NV, ['email' => 'NOV' . $sfx . '@example.org', 'verified' => true]) && (int)user_load($NV)['email_verified'] === 1, 'Discord meldet genau diese Adresse als bestätigt → bestätigt');
$src = (string)file_get_contents($root . '/admin.php');
t((bool)preg_match("/case 'acc_email':.*?email_verified = 0.*?break;/s", $src), 'eigene Adresse ändern setzt „bestätigt“ zurück');
t(str_contains($src, "'user_pw_link' => 'users.manage'") && str_contains($src, 'id="sendPw"') && str_contains($src, 'Neues Passwort senden'), 'Admin: Aktion mit Recht users.manage, Knopf im Formular');
$dict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(str_contains($dict, '"Neues Passwort senden":"Send new password"') && str_contains($dict, '新しいパスワードを送信'), 'Knopftext übersetzt (de/en/fr/ja)');

// ---------- Adresse der Webseite im Link (kein Host-Header-Trick) ----------
$srvBak = $_SERVER; $suBak = setting('site_url', ''); $envBak = getenv('GN_SITE_URL');
set_setting('site_url', ''); putenv('GN_SITE_URL');
$web = function (array $srv) use ($srvBak) { $_SERVER = array_merge($srvBak, ['HTTPS' => 'on', 'SCRIPT_NAME' => '/admin.php'], $srv); return errmsg(fn() => pwl_base('fpm-fcgi')) ?: pwl_base('fpm-fcgi'); };
t($web(['HTTP_HOST' => 'ghostnode.test', 'SERVER_NAME' => 'ghostnode.test']) === 'https://ghostnode.test', 'Link-Adresse: passender Host → https://host');
t($web(['HTTP_HOST' => 'www.ghostnode.test', 'SERVER_NAME' => 'ghostnode.test']) === 'https://www.ghostnode.test', 'Link-Adresse: www.-Variante des vhosts erlaubt');
t(str_contains($web(['HTTP_HOST' => 'evil.example', 'SERVER_NAME' => 'ghostnode.test']), 'nicht eindeutig'), 'Link-Adresse: fremder Host-Kopf (≠ server_name) → abgelehnt');
t(str_contains($web(['HTTP_HOST' => 'ghostnode.test:evil.example', 'SERVER_NAME' => 'ghostnode.test']), 'nicht eindeutig'), 'Link-Adresse: „host:fremd“ → abgelehnt');
t(str_contains($web(['HTTP_HOST' => 'ghostnode.test', 'SERVER_NAME' => 'ghostnode.test', 'HTTPS' => '']), 'nicht eindeutig'), 'Link-Adresse: ohne https → abgelehnt');
putenv('GN_SITE_URL=https://ghostnode.example');
t($web(['HTTP_HOST' => 'evil.example', 'SERVER_NAME' => 'evil.example']) === 'https://ghostnode.example', 'Link-Adresse: GN_SITE_URL geht vor dem Host-Kopf');
putenv('GN_SITE_URL');
$_SERVER = array_merge($srvBak, ['HTTP_HOST' => 'evil.example', 'SERVER_NAME' => 'ghostnode.test']);
$gotMail = false;
// pwl_send läuft hier unter PHP_SAPI cli (fester Rückfall); der Web-Fall ist oben über pwl_base geprüft – hier nur: nie der Host-Kopf
$mailTo = '';
try { pwl_send($owner, $M, function ($to, $sub, $txt) use (&$gotMail, &$mailTo) { $gotMail = true; $mailTo = $txt; return true; }, fn() => true); } catch (Throwable $e) {}
t($gotMail && !str_contains($mailTo, 'evil.example'), 'Senden: Link enthält nie den Host-Kopf der Anfrage');
$_SERVER = $srvBak; set_setting('site_url', $suBak); if ($envBak !== false) putenv('GN_SITE_URL=' . $envBak);

// ---------- Nur diese Wege ändern users.email / email_verified ----------
$writers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $pth = substr((string)$f, strlen($root) + 1);
    if (!str_ends_with($pth, '.php') || preg_match('#^(tools/tests|vendor|\.claude|node_modules|server/pelican-plugins)/#', $pth)) continue;
    if (preg_match_all('/UPDATE\s+users\s+SET[^;\n]*?\b(email|email_verified)\s*=/i', (string)file_get_contents((string)$f), $mm)) $writers[$pth] = count($mm[0]);
}
ksort($writers);
t($writers === ['admin.php' => 2, 'inc/core/accounts.php' => 3], 'nur bekannte Stellen schreiben users.email/email_verified (eigenes Konto, Discord, Registrierung): ' . json_encode($writers));

// ---------- HTTP: admin.php + passwort-neu.php ----------
$cfgFile = $tmp . '/cfg.json'; file_put_contents($cfgFile, json_encode($cfg));
$mailLog = $tmp . '/mails.log';
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($cfgFile, true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__news_mail"] = function ($to, $s, $b, $h) { file_put_contents(' . var_export($mailLog, true) . ', json_encode(["to" => $to, "body" => $b]) . "\n", FILE_APPEND); return true; };'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["admin.php", "passwort-neu.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$srvLog = $tmp . '/srv.log';
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $srvLog, 'a'], 2 => ['file', $srvLog, 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = [], bool $csrf = true): array {
    global $port;
    if ($post !== null && $csrf) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$same = ['Origin: http://127.0.0.1:' . $port];
$httpTok = function () use ($mailLog): string {
    $l = array_values(array_filter(explode("\n", (string)@file_get_contents($mailLog))));
    if (!$l) return '';
    $m = json_decode(end($l), true);
    preg_match('/Content-Type: text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', (string)$m['body'], $x);
    return preg_match('/#t=([A-Za-z0-9_-]{43})/', (string)base64_decode(preg_replace('/\s+/', '', $x[1] ?? '')), $y) ? $y[1] : '';
};
$allTok = [];
try {
    $db->prepare('DELETE FROM pw_links WHERE user_id = ?')->execute([$M]);
    $ja = $tmp . '/jar-admin'; req('/__testlogin/' . $A2, $ja);
    $r = req('/admin.php', $ja, ['action' => 'user_pw_link', 'tab' => 'users', 'id' => (string)$M], $same, false);
    t($r['code'] === 403 && (int)$one('SELECT COUNT(*) FROM pw_links WHERE user_id = ?', [$M]) === 0, 'admin.php ohne CSRF-Token: abgelehnt, kein Link');
    $r = req('/admin.php', $ja, ['action' => 'user_pw_link', 'tab' => 'users', 'id' => (string)$M], $same);
    $loc = preg_match('/^Location: (.+)$/mi', $r['head'], $x) ? urldecode(trim($x[1])) : '';
    $tokH = $httpTok(); $allTok[] = $tokH;
    t($r['code'] === 302 && str_contains($loc, 'Link zum Setzen eines neuen Passworts gesendet') && str_contains($loc, '***@example.org') && pwl_token_ok($tokH), 'admin.php: Link gesendet, Meldung mit maskierter Adresse');
    t(!str_contains($r['head'] . $r['body'], $tokH), 'Admin bekommt das Token nie zu sehen');
    $r = req('/admin.php', $ja, ['action' => 'user_pw_link', 'tab' => 'users', 'id' => (string)$NE], $same);
    $loc = preg_match('/^Location: (.+)$/mi', $r['head'], $x) ? urldecode(trim($x[1])) : '';
    t(str_contains($loc, 'error=') && str_contains($loc, 'Kein Zustellweg – bitte Passwort erzeugen und persönlich weitergeben'), 'admin.php: kein Zustellweg → Hinweis an den Admin');
    $r = req('/admin.php', $ja, ['action' => 'user_pw_link', 'tab' => 'users', 'id' => (string)$O], $same);
    $loc = preg_match('/^Location: (.+)$/mi', $r['head'], $x) ? urldecode(trim($x[1])) : '';
    t(str_contains($loc, 'error=') && (int)$one('SELECT COUNT(*) FROM pw_links WHERE user_id = ?', [$O]) === 0, 'admin.php: Konto der Besitzerin → abgelehnt');
    $jm = $tmp . '/jar-mem'; req('/__testlogin/' . $OM, $jm);
    $r = req('/admin.php', $jm, ['action' => 'user_pw_link', 'tab' => 'users', 'id' => (string)$NV], $same);
    t($r['code'] === 403 && (int)$one('SELECT COUNT(*) FROM pw_links WHERE user_id = ?', [$NV]) === 0, 'admin.php: ohne users.manage → 403');
    $r = req('/admin.php?tab=users', $ja);
    t(str_contains($r['body'], 'id="sendPw"') && str_contains($r['body'], 'form="pwLinkForm"') && str_contains($r['body'], 'id="pwLinkForm"') && preg_match('/<form method="POST" id="pwLinkForm"[^>]*><input type="hidden" name="_csrf"/', $r['body']), 'Formular: Knopf „Neues Passwort senden“ + eigenes POST-Formular mit CSRF-Feld');

    // Seite zum Einlösen
    $jg = $tmp . '/jar-guest';
    $r = req('/passwort-neu.php', $jg);
    t($r['code'] === 200 && preg_match('/^Referrer-Policy: same-origin\r?$/mi', $r['head']) && !preg_match('/^Referrer-Policy: strict/mi', $r['head']) && str_contains($r['head'], 'no-store') && str_contains($r['body'], '<meta name="referrer" content="same-origin">'), 'passwort-neu.php: Referrer-Policy no-referrer, no-store');
    t(str_contains($r['body'], 'name="_csrf"') && str_contains($r['body'], 'assets/js/passwort-neu.js') && !preg_match('/<script>/', (string)file_get_contents($root . '/passwort-neu.php')), 'passwort-neu.php: CSRF-Feld, eigenes Skript als Datei (kein Inline-Skript)');
    // Sitzung des Kontos (soll danach beendet sein)
    $jt = $tmp . '/jar-target'; req('/__testlogin/' . $M, $jt);
    $loggedIn = fn(string $jar) => str_contains(req('/admin.php?tab=account', $jar)['body'], 'name="action" value="logout"');
    t($loggedIn($jt), 'vorher: Konto ist auf einem Gerät angemeldet');
    $r = req('/passwort-neu.php', $jg, ['t' => $tokH, 'password' => 'Http-Passwort-1!', 'password2' => 'Http-Passwort-1!'], $same, false);
    t($r['code'] === 403 && pwl_lookup($tokH) !== null, 'Einlösen ohne CSRF-Token: abgelehnt, Link bleibt');
    $r = req('/passwort-neu.php', $jg, ['t' => pwl_new_token(), 'password' => 'Http-Passwort-1!', 'password2' => 'Http-Passwort-1!'], $same);
    t($r['code'] === 200 && str_contains($r['body'], htmlspecialchars(PWL_BAD_LINK, ENT_QUOTES)), 'unbekannter Link: allgemeine Meldung');
    $r = req('/passwort-neu.php', $jg, ['t' => $tokH, 'password' => 'kurz', 'password2' => 'kurz'], $same);
    t($r['code'] === 200 && str_contains($r['body'], 'mindestens') && pwl_lookup($tokH) !== null, 'zu kurzes Passwort: Hinweis, Link bleibt gültig');
    $r = req('/passwort-neu.php', $jg, ['t' => $tokH, 'password' => 'Http-Passwort-1!', 'password2' => 'Http-Passwort-1!'], $same);
    $loc = preg_match('/^Location: (.+)$/mi', $r['head'], $x) ? urldecode(trim($x[1])) : '';
    t($r['code'] === 302 && str_starts_with($loc, 'admin.php?msg=') && str_contains($loc, 'abgemeldet') && password_verify('Http-Passwort-1!', (string)$one('SELECT password_hash FROM users WHERE id = ?', [$M])), 'Einlösen über die Seite: Passwort gesetzt, weiter zur Anmeldung');
    t(!$loggedIn($jt), 'alte Sitzung des Kontos ist beendet');
    $r = req('/passwort-neu.php', $jg, ['t' => $tokH, 'password' => 'Http-Passwort-2!', 'password2' => 'Http-Passwort-2!'], $same);
    t($r['code'] === 200 && str_contains($r['body'], htmlspecialchars(PWL_BAD_LINK, ENT_QUOTES)) && !str_contains($r['body'], $tokH), 'benutzter Link: allgemeine Meldung, Token nicht wieder in der Seite');
    $log = (string)@file_get_contents($srvLog);
    t($log !== '' && !str_contains($log, $tokH), 'Token nie im Server-Log (nur im Fragment/POST)');
} finally {
    proc_terminate($proc);
    rmrf($tmp);
}

echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
