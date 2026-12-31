<?php
/**
 * Tests für die 📮 Team-Postfächer (inc/modules/inbox.php „Team-Postfächer“, postfach.php, Migration 28): Zustellung an contact@, info@ …
 * genau einmal ins gemeinsame Postfach (keine Kopien bei RootAdmins, keine doppelten), Empfänger-Liste nur mit Mail-Domain,
 * Rechte-Matrix (kein Recht / admin.mail.read / admin.mail.write, Zwei-Faktor, Ansicht als Rolle, gesperrt), gemeinsamer Stand,
 * Trennung eigene ↔ Team-Mails, Senden als contact@ („GhostNode Team“, Tagesgrenze der sendenden Person, Protokoll),
 * Aufräumen, Mailcow-Übersicht (nur contact@) und postfach.php über HTTP (Umschalter nur mit Recht, Standard contact@,
 * gemerkte Wahl, POST-Prüfung je Aktion, Absender beim Senden).
 * Nur Testdaten (Wegwerf-Ordner, Test-Konten) – kein Postfix, kein echter Versand (sendmail ist eine Attrappe).
 *   php tools/tests/teampostfach_test.php                 (SQLite)
 *   php tools/ci/my.php tools/tests/teampostfach_test.php (MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnteam-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('INBOX_SUPERUSERS_FILE', $tmp . '/superusers');
define('SV_SUPERUSERS_FILE', $tmp . '/sv-superusers');
$fake = $tmp . '/sendmail';
file_put_contents($fake, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($tmp . '/sm.args') . "\ncat > " . escapeshellarg($tmp . '/sm.eml') . "\nexit 0\n");
chmod($fake, 0700);
define('MAIL_SENDMAIL', $fake);
define('MCOW_ENV_FILE', $tmp . '/mailcow.env');   // kein Mailcow (Datei fehlt)
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/postfach.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/inbox.php';
require __DIR__ . '/../../inc/modules/mailcow.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$root = dirname(__DIR__, 2);
$now = time();

// ---------- Migration 28 + Rechte ----------
t(SITE_SCHEMA_VERSION >= 28 && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 28 && in_array('team_mail', db_tables($db), true)
    && !array_diff(['box', 'from_addr', 'subject', 'body_text', 'received', 'read_at', 'deleted_at', 'spam', 'rcpt', 'kind', 'folder_id', 'starred', 'trashed_at', 'score', 'message_id'], db_columns($db, 'team_mail'))
    && in_array('team_box', db_columns($db, 'inbox_sent'), true), 'Migration 28: team_mail mit allen Spalten, inbox_sent.team_box (' . $engine . ')');
t(isset(PERMISSIONS['admin.mail.read'], PERMISSIONS['admin.mail.write']) && PERMISSIONS['admin.mail.read'][1] === 'Verwaltung' && PERMISSIONS['admin.mail.write'][1] === 'Verwaltung'
    && str_contains(PERMISSIONS['admin.mail.write'][0], 'schreiben'), 'Rechte admin.mail.read / admin.mail.write (Gruppe Verwaltung)');
t(array_key_first(TEAM_BOXES) === 'contact' && count(array_unique(TEAM_BOXES)) === count(TEAM_BOXES) && max(TEAM_BOXES) < 0 && !array_diff(array_keys(TEAM_BOXES), MAIL_RESERVED),
    'TEAM_BOXES: contact zuerst, feste negative Nummern, alle Namen reserviert (nie ein Konto)');

// ---------- Konten ----------
$mkrole = function (array $perms) use ($db): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['TP' . bin2hex(random_bytes(4))]); $r = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r, $p]);
    return $r;
};
$rNone = $mkrole(['mail.send']); $rRead = $mkrole(['admin.mail.read']); $rWrite = $mkrole(['admin.mail.write']);
$sfx = bin2hex(random_bytes(2)); $PW = 'Test-Passwort-123!';
$UN = auth_create('nora' . $sfx, $PW, $rNone, 'Nora Ohne');
$UR = auth_create('rita' . $sfx, $PW, $rRead, 'Rita Lesen');
$UW = auth_create('wanda' . $sfx, $PW, $rWrite, 'Wanda Schreiben');
$UR0 = auth_create('ralf' . $sfx, $PW, $rRead, 'Ralf ohne 2FA');
$UADM = auth_create('chef' . $sfx, $PW, 1, 'Chefin');
$UWEB = auth_create('wela' . $sfx, $PW, $mkrole(['mail.webmail']), 'Wela Webmail');
$UWR = auth_create('wero' . $sfx, $PW, $mkrole(['mail.webmail', 'admin.mail.read']), 'Wero Webmail+Team');
$old = date('Y-m-d H:i:s', $now - 30 * 86400);
$db->prepare('UPDATE users SET created_at = ? WHERE id IN (?, ?, ?, ?, ?)')->execute([$old, $UN, $UR, $UW, $UR0, $UADM]);
$db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id IN (?, ?, ?, ?, ?)")->execute([$UN, $UR, $UW, $UADM, $UWR]);   // Attrappe: Zwei-Faktor eingerichtet
file_put_contents(INBOX_SUPERUSERS_FILE, '@chef' . $sfx . "\n");
file_put_contents(SV_SUPERUSERS_FILE, '@chef' . $sfx . "\n");
set_setting('inbox_domain', 'post.example.org');
$C = TEAM_BOXES['contact']; $I = TEAM_BOXES['info']; $AB = TEAM_BOXES['abuse'];

// ---------- ohne Mailserver: nur postmaster/abuse@post ----------
set_setting('mail_domain', '');
$ex = inbox_export_addresses($now);
t(in_array('postmaster@post.example.org', $ex, true) && in_array('abuse@post.example.org', $ex, true) && !preg_grep('/^(contact|info|support|webmaster|admin|hostmaster|security)@/', $ex),
    'Liste ohne Mail-Domain: nur postmaster@/abuse@post, keine contact@/info@ …');
t(team_boxes_visible() === ['postmaster', 'abuse'] && team_box_address('contact') === '' && team_box_address('abuse') === 'abuse@post.example.org', 'ohne Mailserver: Umschalter zeigt nur postmaster/abuse');
t(inbox_deliver("From: x@fremd.org\nSubject: c\n\nx", 'contact@example.org', $now) === 67, 'ohne Mail-Domain: contact@ unzustellbar (67)');

// ---------- mit Mailserver ----------
set_setting('mail_domain', 'example.org');
$ex = inbox_export_addresses($now);
t(!array_diff(array_map(fn($b) => $b . '@example.org', array_keys(TEAM_BOXES)), $ex) && !preg_grep('/^(noreply|no-reply|mailer-daemon|root|panel|social|mail|dmarc)@/', $ex),
    'Liste mit Mail-Domain: alle Team-Adressen, noreply/mailer-daemon/root/panel/social/mail/dmarc nie');
t(team_boxes_visible() === array_keys(TEAM_BOXES), 'mit Mailserver (ohne Mailcow): alle Team-Postfächer im Umschalter, contact zuerst');
$cntU = function (int $uid) use ($db) { $s = $db->prepare('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ?'); $s->execute([$uid]); $c = (int)$s->fetchColumn(); $s->closeCursor(); return $c; };
$cntT = function (string $b) use ($db) { $s = $db->prepare('SELECT COUNT(*) FROM team_mail WHERE box = ?'); $s->execute([$b]); $c = (int)$s->fetchColumn(); $s->closeCursor(); return $c; };
$adm0 = $cntU($UADM);
$raw = "From: Kundin <kundin@fremd.org>\nSubject: Frage an das Team\nMessage-ID: <team1@fremd.org>\n\nHallo Team, eine Frage.";
t(inbox_deliver($raw, 'contact@example.org', $now) === 0 && $cntT('contact') === 1 && $cntU($UADM) === $adm0, 'contact@ → genau einmal ins Team-Postfach, keine Kopie bei der RootAdmin');
t(inbox_deliver($raw, 'contact@example.org', $now + 5) === 0 && $cntT('contact') === 1, 'gleiche Message-ID nochmal (Postfix-Wiederholung) → nicht doppelt');
t(inbox_deliver("From: a@fremd.org\nSubject: Info\nMessage-ID: <i1@x>\n\nx", 'info+web@example.org', $now) === 0 && $cntT('info') === 1 && $cntT('contact') === 1, 'info+zusatz@ → eigenes Team-Postfach info');
t(inbox_deliver("From: a@fremd.org\nSubject: Abuse\nMessage-ID: <ab@x>\n\nx", 'abuse@post.example.org', $now) === 0 && $cntT('abuse') === 1 && $cntU($UADM) === $adm0, 'abuse@post.<domain> → Team-Postfach abuse');
t(inbox_deliver("From: a@fremd.org\nSubject: x\n\nx", 'noreply@example.org', $now) === 67 && inbox_deliver("From: a@fremd.org\nSubject: x\n\nx", 'dmarc@example.org', $now) === 67, 'noreply@/dmarc@ bleiben unzustellbar');
t(inbox_deliver("From: s@spam.example\nSubject: Gewinn\nX-Spam-Status: Yes, score=12\nMessage-ID: <sp@x>\n\nKlick", 'contact@example.org', $now + 1) === 0 && count(inbox_list($C, 50, 0, 'spam')) === 1 && count(inbox_list($C)) === 1,
    'Spam-Markierung gilt auch im Team-Postfach (Spam-Ordner)');

// ---------- Trennung eigene ↔ Team-Mails ----------
inbox_deliver("From: p@fremd.org\nSubject: Privat Rita\nMessage-ID: <pr@x>\n\nnur für Rita", 'rita' . $sfx . '@example.org', $now);
$pid = (int)inbox_list($UR)[0]['id'];
$tid = (int)inbox_list($C)[0]['id'];
t(inbox_get($C, $pid) === null || (string)inbox_get($C, $pid)['subject'] !== 'Privat Rita', 'Team-Nummer liest nie eine persönliche Mail');
t(inbox_get($UR, $tid) === null || (string)inbox_get($UR, $tid)['subject'] !== 'Frage an das Team', 'Konto liest nie eine Team-Mail über die eigene Nummer');
t(inbox_list(-99) === [] && inbox_counts(-99)['n'] === 0 && !inbox_mark(-99, $tid, true) && mail_sent_list(-99) === [], 'unbekannte negative Nummer trifft nichts');
t(inbox_folders($C) === [] && !inbox_move($C, $tid, 5) && inbox_caps($C) === [TEAM_CAP_COUNT, TEAM_CAP_BYTES] && inbox_caps($UR) === [INBOX_CAP_COUNT, INBOX_CAP_BYTES], 'Team-Postfach: keine eigenen Ordner, eigene Obergrenze (200 MB)');

// ---------- gemeinsamer Stand ----------
t(inbox_counts($C)['unread'] === 1 && inbox_mark($C, $tid, true, $now) && inbox_counts($C)['unread'] === 0 && inbox_get($C, $tid)['read_at'] !== null, 'gelesen gilt für alle (eine Zeile, gemeinsamer Stand)');
t(inbox_star($C, $tid, true) && (int)inbox_get($C, $tid)['starred'] === 1 && inbox_trash($C, $tid) && count(inbox_list($C, 50, 0, 'trash')) === 1 && inbox_move($C, $tid, 0) && count(inbox_list($C)) === 1,
    'Stern, Papierkorb, zurück in den Posteingang');
t(team_unread_counts()['info'] === 1 && !isset(team_unread_counts()['contact']), 'ungelesen je Team-Postfach (für den Umschalter)');

// ---------- Rechte-Matrix ----------
$u = fn(int $id) => user_load($id);
t(team_mail_denied($u($UN), 'contact') !== '' && team_mail_denied($u($UN), 'contact', true) !== '' && !team_mail_any($u($UN)), 'ohne Recht: weder lesen noch schreiben, kein Umschalter');
t(team_mail_denied($u($UR), 'contact') === '' && team_mail_denied($u($UR), 'contact', true) !== '' && team_mail_any($u($UR)), 'admin.mail.read: lesen ja, schreiben nein');
t(team_mail_denied($u($UW), 'contact') === '' && team_mail_denied($u($UW), 'contact', true) === '', 'admin.mail.write: schreiben (enthält lesen)');
t(team_mail_denied($u($UADM), 'security', true) === '', 'Administratoren-Systemrolle (RootAdmin) hat alles');
t(str_contains(team_mail_denied($u($UR0), 'contact'), 'Zwei-Faktor'), 'Recht ohne eingerichtete Zwei-Faktor-Anmeldung → verweigert');
t(team_mail_denied($u($UR), 'gibtsnicht') !== '' && team_mail_denied(['preview' => 1] + $u($UW), 'contact') !== '' && team_mail_denied(null, 'contact') !== '', 'unbekanntes Postfach, „Ansicht als Rolle“, nicht angemeldet → verweigert');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UW]);
t(str_contains(team_mail_denied($u($UW) ?: ['id' => $UW, 'permissions' => ['admin.mail.write']], 'contact'), 'gesperrt'), 'gesperrtes Konto → verweigert');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$UW]);

// ---------- Senden als Team-Postfach ----------
$sentArgs = [];
$tr = function (string $from, array $rcpts, string $raw) use (&$sentArgs) { $sentArgs = [$from, $rcpts, $raw]; return [true, 'ok']; };
$err = '';
try { mail_send($u($UR), 'kundin@fremd.org', 'Re: Frage', 'Antwort', $tid, $tr, $now, 'contact'); } catch (InboxError $e) { $err = $e->getMessage(); }
t($err !== '' && $sentArgs === [], 'nur lesen: Senden als contact@ verweigert');
$err = '';
try { mail_send($u($UN), 'kundin@fremd.org', 'x', 'y', 0, $tr, $now, 'contact'); } catch (InboxError $e) { $err = $e->getMessage(); }
t($err !== '' && $sentArgs === [], 'ohne Recht (nur mail.send): Senden als contact@ verweigert');
$before = mail_sent_today($UW, $now);
$sid = mail_send($u($UW), 'kundin@fremd.org', 'Re: Frage an das Team', 'Antwort vom Team', $tid, $tr, $now, 'contact');
$row = $db->query('SELECT * FROM inbox_sent WHERE id = ' . $sid)->fetch(PDO::FETCH_ASSOC);
t($sentArgs[0] === 'contact@example.org' && str_contains($sentArgs[2], 'From: "GhostNode Team" <contact@example.org>') && str_contains($sentArgs[2], 'In-Reply-To: <team1@fremd.org>'),
    'Absender contact@example.org mit Name „GhostNode Team“, Antwort verweist auf die Team-Mail');
t($row && (string)$row['team_box'] === 'contact' && (int)$row['user_id'] === $UW && mail_sent_today($UW, $now) === $before + 1, 'gesendet: team_box gesetzt, zählt zur Tagesgrenze der sendenden Person');
t(count(mail_sent_list($C)) === 1 && !array_filter(mail_sent_list($UW), fn($r) => (int)$r['id'] === $sid) && mail_sent_get($C, $sid) !== null && mail_sent_get($UW, $sid) === null,
    '„Gesendet“: im Team-Postfach sichtbar, nicht im eigenen');
$au = $db->query("SELECT action, detail FROM audit_log WHERE action LIKE 'Team-Postfach:%' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t($au && $au['action'] === 'Team-Postfach: Mail gesendet' && str_contains((string)$au['detail'], 'contact@example.org') && !str_contains((string)$au['detail'], 'Antwort vom Team'), 'Protokoll: Senden als Team (Adresse, ohne Inhalt)');
$err = '';
$noTeam = (int)$db->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM team_mail')->fetchColumn();
$db->prepare('UPDATE inbox_mail SET id = ? WHERE id = ?')->execute([$noTeam, $pid]); $pid = $noTeam;   // persönliche Nummer, die es im Team-Postfach sicher nicht gibt
try { mail_send($u($UW), 'y@fremd.org', 'x', 'y', $pid, $tr, $now, 'contact'); } catch (InboxError $e) { $err = $e->getMessage(); }
t($err !== '' && inbox_get($UR, $pid) !== null, 'Antwort auf eine persönliche Mail-Nummer aus dem Team-Postfach → abgelehnt');
$sentArgs = [];
$pidW = 0; inbox_deliver("From: q@fremd.org\nSubject: Privat W\nMessage-ID: <pw@x>\n\nx", 'wanda' . $sfx . '@example.org', $now); $pidW = (int)inbox_list($UW)[0]['id'];
try { mail_send($u($UN), 'z@fremd.org', 'eigen', 'text', 0, $tr, $now); } catch (InboxError $e) { /* egal */ }
t(($sentArgs[0] ?? '') === 'nora' . $sfx . '@example.org', 'eigenes Postfach: Absender bleibt die eigene Adresse (unverändert)');

// ---------- 👑 RootAdmin ohne Mail-Limits + mail.admin liest Team-Postfächer (Besitzerin 2026-12-20) ----------
$UMA = auth_create('mada' . $sfx, $PW, $mkrole(['mail.admin', 'mail.send']), 'Mada Admin-Postfach');
$db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([$old, $UMA]);
$db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$UMA]);
t(team_mail_denied($u($UMA), 'contact') === '' && team_mail_any($u($UMA)), 'mail.admin: Team-Postfach lesen ja, Umschalter sichtbar');
t(team_mail_denied($u($UMA), 'contact', true) !== '' && team_send_denied($u($UMA), 'contact') !== '', 'mail.admin: Schreiben als Team-Postfach nein');
t(team_mail_denied(['preview' => 1] + $u($UMA), 'contact') !== '', 'mail.admin: nicht in „Ansicht als Rolle“');
$db->prepare("UPDATE users SET totp_secret = '' WHERE id = ?")->execute([$UMA]);
t(str_contains(team_mail_denied($u($UMA), 'contact'), 'Zwei-Faktor'), 'mail.admin ohne Zwei-Faktor → verweigert');
$db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$UMA]);
t(!empty(PERMISSIONS['mail.admin']) && str_contains(PERMISSIONS['mail.admin'][0], 'Team-Postfächer lesen'), 'Rechtebeschreibung mail.admin nennt Team-Postfächer lesen');
$rcp = fn(int $k) => implode(', ', array_map(fn($i) => 'r' . $i . '@fremd.org', range(1, $k)));
$tryS = function (array $user, int $k, string $box = '') use ($rcp, $tr, $now): string { try { mail_send($user, $rcp($k), 's', 'b', 0, $tr, $now, $box); return ''; } catch (InboxError $e) { return $e->getMessage(); } };
t(mail_unlimited($u($UADM)) && !mail_unlimited($u($UW)) && !mail_unlimited(['preview' => 1] + $u($UADM)) && !mail_unlimited(null), 'mail_unlimited: nur RootAdmin, nie in der Vorschau');
t($tryS($u($UADM), 11) === '' && $tryS($u($UADM), 60) === '', 'RootAdmin: 11 und 60 Empfänger ok (eigenes Postfach)');
t($tryS($u($UADM), 101) !== '' && $tryS($u($UADM), 100) === '', 'RootAdmin: 101 Empfänger abgelehnt, 100 ok (technische Obergrenze)');
t(mail_sent_today($UADM, $now) > MAIL_DAILY_CAP && $tryS($u($UADM), 1) === '', 'RootAdmin: weitere Mail nach über 50 Empfängern am Tag ok (kein Tageslimit)');
t($tryS($u($UADM), 20, 'contact') === '', 'RootAdmin: auch als Team-Postfach über 10 Empfänger ok');
t($tryS(['preview' => 1] + $u($UADM), 11) !== '', 'RootAdmin in „Ansicht als Rolle“: kein Senden');
t($tryS($u($UW), 11, 'contact') !== '' && str_contains($tryS($u($UW), 11, 'contact'), 'Höchstens 10'), 'normales Konto: 11 Empfänger abgelehnt (Team-Postfach, unverändert)');
$db->prepare('INSERT INTO inbox_sent (user_id, from_addr, to_addrs, subject, body_text, sent_at, message_id, rcpt_count, status, team_box) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
    ->execute([$UW, 'x@example.org', '', '', '', $now - 60, 'cap@x', MAIL_DAILY_CAP - mail_sent_today($UW, $now), 'sent', '']);
t(str_contains($tryS($u($UW), 1, 'contact'), 'Tagesgrenze') && mail_sent_today($UW, $now) === MAIL_DAILY_CAP, 'normales Konto: Tagesgrenze 50 unverändert');
$db->exec("DELETE FROM inbox_sent WHERE message_id = 'cap@x'");   // Aufräumen für die HTTP-Tests unten
$au = $db->query("SELECT action FROM audit_log WHERE action LIKE 'Team-Postfach: Mail gesendet' ORDER BY id DESC LIMIT 1")->fetchColumn();
t($au === 'Team-Postfach: Mail gesendet', 'Protokoll bleibt bei RootAdmin-Sendungen');

// ---------- Mailcow-Übersicht ----------
t(mcow_pull_box($C) === ['user_id' => $C, 'address' => 'contact@example.org', 'state' => 1] && mcow_pull_box($I) === null && !team_mailcow(), 'Mailcow: nur contact@ wird in die Übersicht geholt (geteiltes Admin-Postfach)');

// ---------- 🌐 GhostMail: ohne Team-Recht zum Webmailer (nur wenn eingerichtet) ----------
t(postfach_webmail_redirect($u($UWEB), 'site.test') === '', 'Webmail: ohne Einstellung „webmail_url“/Mail-Programme → hier bleiben (kein toter Link)');
set_setting('mailprog_on', '1'); set_setting('webmail_url', 'https://mail.example.org');
t(postfach_webmail_redirect($u($UWEB), 'site.test') === 'https://mail.example.org/', 'Webmail (Roundcube, mp_webmail_url): mail.webmail ohne Team-Recht → https://mail.example.org/');
t(postfach_webmail_redirect($u($UN), 'site.test') === '' && postfach_webmail_redirect($u($UWR), 'site.test') === '' && postfach_webmail_redirect($u($UR), 'site.test') === '',
    'Webmail: ohne mail.webmail bzw. mit Team-Recht (admin.mail.read) → keine Weiterleitung');
t(postfach_webmail_redirect(['preview' => 1] + $u($UWEB), 'site.test') === '' && postfach_webmail_redirect($u($UWEB), 'mail.example.org:443') === '' && postfach_webmail_redirect(null) === '',
    'Webmail: nicht bei „Ansicht als Rolle“, nie auf den eigenen Host (keine Schleife), nicht ohne Anmeldung');
set_setting('mail_domain', '');
t(postfach_webmail_redirect($u($UWEB), 'site.test') === '', 'Webmail: Mailserver aus → hier bleiben');
set_setting('mail_domain', 'example.org');
// Mailcow umgeschaltet: GhostMail (mcow_urls) – nur mit bestätigtem Postfach
$mcowEnv = "MCOW_API_URL='http://127.0.0.1:18097'\nMCOW_API_KEY='" . str_repeat('k', 32) . "'\nMCOW_HOST='mail.example.org'\nMCOW_LIVE='1'\nMCOW_IMAP='127.0.0.1:10993'\nMCOW_SMTP='127.0.0.1:10587'\nMCOW_MASTER_USER='gnmaster'\nMCOW_MASTER_PASS='" . str_repeat('p', 32) . "'\n";
file_put_contents(MCOW_ENV_FILE, $mcowEnv);
mcow_env(true);
$w1 = postfach_webmail_redirect($u($UWEB), 'site.test');
$db->prepare('INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (?, ?, 1, ?, ?)')->execute([$UWEB, 'wela' . $sfx . '@example.org', $now, $now]);
$w2 = postfach_webmail_redirect($u($UWEB), 'site.test');
t(team_mailcow() && $w1 === '' && $w2 === 'https://mail.example.org/' && team_boxes_visible()[0] === 'contact', 'Webmail mit Mailcow (GhostMail, mcow_urls): erst mit bestätigtem Postfach, sonst hier bleiben');
unlink(MCOW_ENV_FILE); mcow_env(true);
set_setting('webmail_url', '');

// ---------- MCP-Konnektor bleibt beim eigenen Postfach ----------
$mcp = (string)file_get_contents($root . '/inc/modules/mcpconn_mail.php');
t(!str_contains($mcp, 'team_') && !str_contains($mcp, 'TEAM_BOXES'), 'GhostMail-Konnektor (Claude) kennt keine Team-Postfächer');

// ---------- Aufräumen ----------
inbox_deliver("From: alt@fremd.org\nSubject: Alt\nMessage-ID: <alt@x>\n\nx", 'support@example.org', $now - 100 * 86400);
$b0 = $cntT('support');
inbox_cleanup($now);
t($b0 === 1 && $cntT('support') === 0, 'Aufräumen: Team-Mails nach 90 Tagen weg');

// ---------- postfach.php über HTTP ----------
file_put_contents($tmp . '/cfg.json', json_encode(db_is_mysql() ? db_config() : null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("INBOX_SUPERUSERS_FILE", ' . var_export(INBOX_SUPERUSERS_FILE, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); define("MAIL_SENDMAIL", ' . var_export($fake, true) . '); define("MCOW_ENV_FILE", ' . var_export(MCOW_ENV_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (preg_match("~^/__testlogin(2fa)?/(\\\\d+)$~", $u, $m)) { require "inc/core/pages.php"; $x = user_load((int)$m[2]); auth_start_session($x); if ($m[1] !== "") twofa_session_mark($x, ["totp"]); echo "ok"; exit; }'
    . ' if ($u !== "/postfach.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/postfach.php"; require "postfach.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null): array {
    global $port;
    $hdr = ['Origin: http://127.0.0.1:' . $port];
    if ($post !== null) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$auditN = fn() => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Team-Postfach:%'")->fetchColumn();
try {
    // ohne Recht: alles wie bisher, kein Hinweis
    $jN = $tmp . '/jN'; req('/__testlogin2fa/' . $UN, $jN);
    $r = req('/postfach.php', $jN);
    t($r['code'] === 200 && !str_contains($r['body'], 'name="box"') && !str_contains($r['body'], 'Team-Postfach') && !str_contains($r['body'], 'contact@') && str_contains($r['body'], 'nora' . $sfx . '@example.org') && str_contains($r['body'], 'href="postfach.php?ordner=spam"'),
        'HTTP ohne Recht: kein Umschalter, kein Hinweis auf Team-Postfächer, Links unverändert');
    $a0 = $auditN();
    $r = req('/postfach.php', $jN, ['action' => 'read', 'id' => $tid, 'box' => 'contact']);
    $r2 = req('/postfach.php?box=contact&id=' . $tid, $jN);
    t($r['code'] === 302 && $auditN() === $a0 + 1 && !str_contains($r2['body'], 'Frage an das Team'), 'HTTP ohne Recht: POST mit box=contact abgelehnt + protokolliert, ?box=contact zeigt nichts');

    // nur lesen
    $jR = $tmp . '/jR'; req('/__testlogin2fa/' . $UR, $jR);
    $r = req('/postfach.php', $jR);
    t($r['code'] === 200 && preg_match('/<option value="contact" selected/', $r['body']) && str_contains($r['body'], 'Frage an das Team') && !str_contains($r['body'], 'Privat Rita') && str_contains($r['body'], 'pf-box'),
        'HTTP lesen: Standard ist contact@ (Team-Mails, keine eigenen)');
    t(str_contains($r['body'], 'admin.mail.write') && !str_contains($r['body'], 'neu=1') && preg_match('/<option value="mein"/', $r['body']) && strpos($r['body'], 'value="contact"') < strpos($r['body'], 'value="mein"'),
        'HTTP lesen: kein „Verfassen“, Hinweis auf admin.mail.write; Team-Postfächer zuerst, dann das eigene');
    $r = req('/postfach.php?box=contact&id=' . $tid, $jR);
    t(str_contains($r['body'], 'Frage an das Team') && !str_contains($r['body'], 'antwort=') && str_contains($r['body'], 'name="box" value="contact"'), 'HTTP lesen: Team-Mail öffnen, ohne „Antworten“, Formulare nennen das Postfach');
    $r = req('/postfach.php', $jR, ['action' => 'send', 'box' => 'contact', 'to' => 'x@fremd.org', 'subject' => 'x', 'body' => 'y']);
    t($r['code'] === 302 && !$db->query("SELECT COUNT(*) FROM inbox_sent WHERE to_addrs = 'x@fremd.org'")->fetchColumn(), 'HTTP lesen: Senden als contact@ per POST abgelehnt');
    $a0 = $auditN();
    $r = req('/postfach.php', $jR, ['action' => 'spam', 'id' => $tid, 'box' => 'contact']);
    t($r['code'] === 302 && str_contains($r['head'], 'box=contact') && (int)inbox_get($C, $tid)['spam'] === 1 && $auditN() === $a0 + 1, 'HTTP lesen: als Spam markieren wirkt im Team-Postfach, protokolliert, bleibt im Postfach');
    inbox_mark_spam($C, $tid, false);
    $r = req('/postfach.php', $jR, ['action' => 'delete', 'id' => $pid, 'box' => 'contact']);
    t(inbox_get($UR, $pid) !== null && inbox_get($UR, $pid)['trashed_at'] === null, 'HTTP: Team-Aktion mit einer persönlichen Nummer ändert die persönliche Mail nie');
    $r = req('/postfach.php?id=' . $pid, $jR);
    t(str_contains($r['body'], 'Privat Rita'), 'HTTP: ?id= ohne box (Widget, Benachrichtigung) meint das eigene Postfach');
    req('/postfach.php?box=mein', $jR);
    $r = req('/postfach.php', $jR);
    t(preg_match('/<option value="mein" selected/', $r['body']) && str_contains($r['body'], 'Privat Rita') && user_pref($UR, 'pf_box', '') === 'mein', 'HTTP: Wahl wird gemerkt (user_pref pf_box)');
    req('/postfach.php?box=info', $jR);
    t(user_pref($UR, 'pf_box', '') === 'info', 'HTTP: Wechsel auf info@ gemerkt');

    // Eigenes Postfach ausblenden: weg aus der Auswahl, nie gemischt, Hinweis bei neuen Mails, jederzeit erreichbar und zurück
    req('/postfach.php?box=mein', $jR);
    $r = req('/postfach.php', $jR, ['action' => 'own_box', 'hide' => '1']);
    inbox_mark($UR, $pid, false);
    $r = req('/postfach.php', $jR);
    t(preg_match('/<option value="contact" selected/', $r['body']) && !str_contains($r['body'], 'value="mein"') && !str_contains($r['body'], 'Privat Rita') && preg_match('/data-pf-own><a href="postfach\.php\?box=mein"/', $r['body']),
        'HTTP ausgeblendet: contact@ statt eigenem Postfach, eigenes nicht in der Auswahl, Hinweis auf neue Mails ohne Inhalt');
    $r = req('/postfach.php?box=mein', $jR); $r2 = req('/postfach.php', $jR);
    t(str_contains($r['body'], 'Privat Rita') && !str_contains($r2['body'], 'Privat Rita') && user_pref($UR, 'pf_box', '') !== 'mein', 'HTTP ausgeblendet: über den Link weiter lesbar, danach wieder contact@');
    inbox_mark($UR, $pid, true);
    $r = req('/postfach.php?id=' . $pid, $jR); $r2 = req('/postfach.php', $jR);
    t(str_contains($r['body'], 'Privat Rita') && !str_contains($r2['body'], 'data-pf-own>'), 'HTTP ausgeblendet: Benachrichtigungs-Link öffnet die eigene Mail, ohne Ungelesenes kein Hinweis');
    req('/postfach.php', $jR, ['action' => 'own_box', 'hide' => '0']);
    $r = req('/postfach.php', $jR);
    t(preg_match('/<option value="mein"/', $r['body']) && user_pref($UR, 'pf_own_hide', '') === '0', 'HTTP: eigenes Postfach wieder in der Auswahl');
    req('/postfach.php', $jN, ['action' => 'own_box', 'hide' => '1']);
    t(user_pref($UN, 'pf_own_hide', '') === '', 'HTTP ohne Recht: Ausblenden wirkt nicht (das eigene Postfach bleibt)');
    $jO = $tmp . '/jO'; req('/__testlogin2fa/' . roles_owner_id(), $jO);
    $r = req('/postfach.php', $jO);
    t(roles_owner_id() > 0 && !str_contains($r['body'], 'value="mein"') && str_contains($r['body'], 'contact@'), 'HTTP Besitzerin: eigenes Postfach ist von Anfang an ausgeblendet');
    // Besitzerin 2026-12-31: Hinweis auf das eigene Postfach führt mit Mailcow dorthin, die Zahl kommt von dort
    $OW = roles_owner_id();
    file_put_contents(MCOW_ENV_FILE, $mcowEnv);
    $db->prepare('INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (?, ?, 1, ?, ?)')->execute([$OW, 'ow' . $sfx . '@example.org', time(), time()]);
    user_pref_set($OW, 'mcow_unseen', '127:' . time());
    $r = req('/postfach.php', $jO);
    t(preg_match('~data-pf-own><a href="https://mail\.example\.org/" rel="noreferrer">Neue Mails in deinem eigenen Postfach</a> <span class="pf-n">127<~', $r['body']) === 1 && !str_contains($r['body'], 'value="mein"'), 'HTTP Besitzerin mit Mailcow: Hinweis öffnet Mailcow, Zahl aus Mailcow, Auswahl nur contact@');
    user_pref_set($OW, 'mcow_unseen', '0:' . time());
    t(!str_contains(req('/postfach.php', $jO)['body'], 'data-pf-own>'), 'HTTP mit Mailcow: nichts Ungelesenes → kein Hinweis');
    $db->prepare('DELETE FROM mailcow_box WHERE user_id = ?')->execute([$OW]); user_pref_delete($OW, 'mcow_unseen');
    unlink(MCOW_ENV_FILE);
    req('/postfach.php?box=info', $jR);

    // 🛡️ nur mail.admin (Besitzerin 2026-12-20): Team-Postfach lesen inkl. Lese-Aktionen (wie admin.mail.read), nie schreiben
    $jMA = $tmp . '/jMA'; req('/__testlogin2fa/' . $UMA, $jMA);
    $r = req('/postfach.php?box=contact&id=' . $tid, $jMA);
    t($r['code'] === 200 && str_contains($r['body'], 'Frage an das Team') && !str_contains($r['body'], 'antwort=') && !str_contains($r['body'], 'neu=1'), 'HTTP mail.admin: Team-Mail lesen, ohne „Antworten“/„Verfassen“');
    $a0 = $auditN();
    $r = req('/postfach.php', $jMA, ['action' => 'spam', 'id' => $tid, 'box' => 'contact']);
    t($r['code'] === 302 && str_contains($r['head'], 'box=contact') && (int)inbox_get($C, $tid)['spam'] === 1 && $auditN() === $a0 + 1, 'HTTP mail.admin: Lese-Aktion (Spam) im Team-Postfach wirkt, protokolliert');
    inbox_mark_spam($C, $tid, false);
    $r = req('/postfach.php', $jMA, ['action' => 'send', 'box' => 'contact', 'to' => 'ma@fremd.org', 'subject' => 'x', 'body' => 'y']);
    t($r['code'] === 302 && !$db->query("SELECT COUNT(*) FROM inbox_sent WHERE to_addrs = 'ma@fremd.org'")->fetchColumn(), 'HTTP mail.admin: Senden als contact@ per POST abgelehnt');

    // 👑 RootAdmin: lange Empfängerliste (100 Adressen > 3000 Zeichen) wird nie still abgeschnitten
    $jA = $tmp . '/jA'; req('/__testlogin2fa/' . $UADM, $jA);
    $r = req('/postfach.php?neu=1&box=mein', $jA);
    t(str_contains($r['body'], 'höchstens ' . MAIL_MAX_RCPT_ROOT) && !preg_match('/name="to"[^>]*maxlength="3000"/', $r['body']), 'HTTP RootAdmin: Formular nennt 100 Empfänger, Feld nicht auf 3000 Zeichen begrenzt');
    $long = implode(', ', array_map(fn($i) => 'empfaenger-nummer-' . $i . '@lange-domain.example.com', range(1, 100)));
    $r = req('/postfach.php', $jA, ['action' => 'send', 'box' => 'mein', 'to' => $long, 'subject' => 'lang', 'body' => 'x']);
    $row = $db->query("SELECT rcpt_count, to_addrs FROM inbox_sent WHERE subject = 'lang' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    t(strlen($long) > 3000 && $row && (int)$row['rcpt_count'] === 100 && str_contains((string)$row['to_addrs'], 'empfaenger-nummer-100@lange-domain.example.com'), 'HTTP RootAdmin: 100 Empfänger mit über 3000 Zeichen vollständig gesendet');
    $r = req('/postfach.php', $jA, ['action' => 'send', 'box' => 'mein', 'to' => str_repeat('a', 30000) . '@x.example.com', 'subject' => 'zulang', 'body' => 'x']);
    t($r['code'] === 302 && !$db->query("SELECT COUNT(*) FROM inbox_sent WHERE subject = 'zulang'")->fetchColumn(), 'HTTP: zu lange Empfängerliste abgelehnt, nicht abgeschnitten gesendet');
    $r = req('/postfach.php', $jN, ['action' => 'send', 'box' => 'mein', 'to' => 'a@fremd.de' . str_repeat(' ', 2976) . ' kurz@fremd.example.com', 'subject' => 'abgeschnitten', 'body' => 'x']);
    t(!$db->query("SELECT COUNT(*) FROM inbox_sent WHERE subject = 'abgeschnitten'")->fetchColumn(), 'HTTP: normales Konto – nichts wird durch Abschneiden zu einer anderen Adresse');

    // Recht, aber Anmeldung ohne zweiten Faktor
    $jR2 = $tmp . '/jR2'; req('/__testlogin/' . $UR, $jR2);
    $r = req('/postfach.php?box=contact', $jR2);
    t(str_contains($r['body'], 'ohne zweiten Faktor') && !str_contains($r['body'], 'Frage an das Team'), 'HTTP: Anmeldung ohne 2FA → Hinweis, Team-Mails bleiben verborgen');
    t(!preg_match('/<option value="[a-z]+"[^>]*>📮[^<]*\(\d+\)</u', $r['body']), 'HTTP: Anmeldung ohne 2FA → keine Zahl ungelesener Team-Mails im Umschalter');
    $jR0 = $tmp . '/jR0'; req('/__testlogin2fa/' . $UR0, $jR0);
    $r = req('/postfach.php?box=contact', $jR0);
    t(str_contains($r['body'], 'Zwei-Faktor') && !str_contains($r['body'], 'Frage an das Team'), 'HTTP: Konto ohne 2FA → Hinweis, keine Team-Mails');

    // schreiben
    $jW = $tmp . '/jW'; req('/__testlogin2fa/' . $UW, $jW);
    $r = req('/postfach.php?box=contact&antwort=' . $tid, $jW);
    t(str_contains($r['body'], 'GhostNode Team &lt;contact@example.org&gt;') && str_contains($r['body'], 'value="send"') && str_contains($r['body'], 'name="box" value="contact"'), 'HTTP schreiben: Antwort-Formular mit Absender „GhostNode Team <contact@…>“');
    @unlink($tmp . '/sm.eml');
    $r = req('/postfach.php', $jW, ['action' => 'send', 'box' => 'contact', 'reply' => $tid, 'to' => 'kundin@fremd.org', 'subject' => 'Re: Frage', 'body' => 'Antwort über die Seite']);
    $eml = (string)@file_get_contents($tmp . '/sm.eml');
    t($r['code'] === 302 && str_contains($r['head'], 'ordner=gesendet') && str_contains($r['head'], 'box=contact') && str_contains($eml, '<contact@example.org>') && in_array('contact@example.org', (array)@file($tmp . '/sm.args', FILE_IGNORE_NEW_LINES), true),
        'HTTP schreiben: gesendet über sendmail mit -f contact@example.org');
    $r = req('/postfach.php?box=contact&ordner=gesendet', $jW);
    t(str_contains($r['body'], 'An: kundin@fremd.org') && str_contains($r['body'], 'Wanda Schreiben'), 'HTTP: „Gesendet“ im Team-Postfach zeigt, wer geschrieben hat');
    // 🌐 GhostMail-Weiterleitung über HTTP
    $jWeb = $tmp . '/jWeb'; req('/__testlogin2fa/' . $UWEB, $jWeb);
    $r = req('/postfach.php', $jWeb);
    t($r['code'] === 200 && str_contains($r['body'], 'wela' . $sfx . '@example.org'), 'HTTP Webmail nicht eingerichtet: eigenes Postfach wie bisher');
    set_setting('webmail_url', 'https://mail.example.org');
    $r = req('/postfach.php?ordner=spam', $jWeb);
    t($r['code'] === 302 && preg_match('~^Location: https://mail\.example\.org/\r?$~mi', $r['head']), 'HTTP: ohne Team-Recht mit mail.webmail → 302 zu https://mail.example.org/');
    inbox_deliver("From: z@fremd.org\nSubject: W\nMessage-ID: <w1@x>\n\nx", 'wela' . $sfx . '@example.org', $now);
    $r = req('/postfach.php', $jWeb, ['action' => 'readall']);
    t($r['code'] === 303 && str_contains($r['head'], 'mail.example.org') && inbox_counts($UWEB)['unread'] === 1, 'HTTP: POST im Webmail-Modus → 303 zum Webmailer, Aktion nicht ausgeführt');
    $r = req('/postfach.php?ordner=programme', $jWeb);
    t($r['code'] === 200 && !str_contains($r['head'], 'mail.example.org'), 'HTTP Webmail-Modus: „📱 Mail-Programm“ (App-Passwörter) bleibt erreichbar – keine Weiterleitung');
    $r = req('/postfach.php?ordner=filter', $jWeb);
    t($r['code'] === 200, 'HTTP Webmail-Modus: „⚙ Filter“ (Abwesenheitsnotiz abschalten) bleibt erreichbar');
    $r = req('/postfach.php', $jWeb, ['action' => 'apppw_revoke', 'id' => '999999']);
    t($r['code'] === 302 && str_contains($r['head'], 'ordner=programme') && !str_contains($r['head'], 'mail.example.org'), 'HTTP Webmail-Modus: App-Passwort widerrufen wird ausgeführt, nicht zum Webmailer umgeleitet');
    $r = req('/postfach.php', $jN);
    t($r['code'] === 200 && !str_contains($r['body'], 'name="box"'), 'HTTP: ohne mail.webmail → eigenes Postfach (keine Weiterleitung)');
    $jWR = $tmp . '/jWR'; req('/__testlogin2fa/' . $UWR, $jWR);
    $r = req('/postfach.php', $jWR);
    t($r['code'] === 200 && str_contains($r['body'], 'name="box"') && preg_match('/<option value="mein"/', $r['body']), 'HTTP: admin.mail.read + mail.webmail → keine Weiterleitung, Umschalter mit „Mein Postfach“');
    set_setting('webmail_url', '');
    $r = req('/postfach.php?box=contact', $jW);
    t(!str_contains($r['body'], 'ordner=filter') && !str_contains($r['body'], 'Postfach leeren') && !preg_match('/\son[a-z]+="/i', $r['body']), 'HTTP: im Team-Postfach kein Filter-Bereich, kein „Postfach leeren“, keine Inline-Handler');
} finally { proc_terminate($proc); proc_close($proc); }
$log = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/PHP (Warning|Fatal|Notice|Deprecated)/', $log), 'HTTP: keine PHP-Warnungen' . (preg_match('/PHP (Warning|Fatal|Notice|Deprecated)[^\n]*/', $log, $mm) ? ' – ' . $mm[0] : ''));

echo "\n" . ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
