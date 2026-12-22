<?php
/**
 * Tests für den öffentlichen Mailserver (Phase 2 des Postfachs, inc/modules/inbox.php, tools/inbox-deliver.php, postfach.php,
 * inc/admin/mail_card.php): Adressen <name>@<domain> (Benutzername, Alias nach Umbenennung, reservierte und ungeeignete Namen,
 * Sammeladressen an die RootAdmin), Empfänger-Liste für Postfix, Spam-Markierung + Ordner, Unzustellbar-Meldungen ins Postfach
 * des Absenders, Schreiben/Antworten (eigener Absender, Empfänger- und Tagesgrenze, Recht, gesperrtes Konto, Header-Injection).
 * Nur Testdaten (Wegwerf-Ordner, Test-Konten) – kein Postfix, kein echter Versand (sendmail ist eine Attrappe).
 *   php tools/tests/mail_test.php                 (SQLite)
 *   php my.php tools/tests/mail_test.php          (gleiche Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmail-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('INBOX_SUPERUSERS_FILE', $tmp . '/superusers');
define('SV_SUPERUSERS_FILE', $tmp . '/sv-superusers');
$fake = $tmp . '/sendmail';
file_put_contents($fake, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($tmp . '/sm.args') . "\ncat > " . escapeshellarg($tmp . '/sm.eml') . "\nexit 0\n");
chmod($fake, 0700);
define('MAIL_SENDMAIL', $fake);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/postfach.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/inbox.php';
require __DIR__ . '/../../inc/core/tasks.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$root = dirname(__DIR__, 2);
$now = time();

// ---------- Migration 6 ----------
$cols = db_columns($db, 'inbox_mail');
t(!array_diff(['spam', 'rcpt', 'kind'], $cols) && !array_diff(['local', 'user_id', 'expires'], db_columns($db, 'inbox_alias'))
    && !array_diff(['user_id', 'from_addr', 'to_addrs', 'rcpt_count', 'status', 'sent_at', 'deleted_at'], db_columns($db, 'inbox_sent'))
    && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 6, 'Migration 6: inbox_mail.spam/rcpt/kind, inbox_alias, inbox_sent (' . $engine . ')');
t(isset(PERMISSIONS['mail.send']), 'Recht mail.send vorhanden');

// ---------- Konten ----------
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MailT' . bin2hex(random_bytes(3))]); $rid = (int)$db->lastInsertId();
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MailS' . bin2hex(random_bytes(3))]); $rsend = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rsend, 'mail.send']);
$sfx = bin2hex(random_bytes(2));
$UA = auth_create('Anna' . $sfx, 'Test-Passwort-123!', $rsend, 'Anna Ä. "Test"');
$UB = auth_create('bert' . $sfx, 'Test-Passwort-123!', $rid, 'Bert');
$UJ = auth_create('jürgen' . $sfx, 'Test-Passwort-123!', $rsend, 'Jürgen');
$UR = auth_create('Info', 'Test-Passwort-123!', $rid, 'Reserviert');
$UD = auth_create('.dot' . $sfx, 'Test-Passwort-123!', $rid, 'Punkt');
$UADM = auth_create('chef' . $sfx, 'Test-Passwort-123!', 1, 'Chefin');
$UX = auth_create('gesperrt' . $sfx, 'Test-Passwort-123!', $rsend, 'Gesperrt');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UX]);
$old = date('Y-m-d H:i:s', $now - 30 * 86400);
$db->prepare('UPDATE users SET created_at = ? WHERE id IN (?, ?, ?, ?)')->execute([$old, $UA, $UB, $UJ, $UX]);
file_put_contents(SV_SUPERUSERS_FILE, '@chef' . $sfx . "\n");   // RootAdmin-Liste (Besitzerin 2026-12-20: RootAdmin ohne Mail-Limits)
$la = strtolower('Anna' . $sfx); $lb = 'bert' . $sfx;

// ---------- Mailserver aus: nur u<ID>@post ----------
set_setting('inbox_domain', 'post.example.org');
t(!mail_enabled() && inbox_resolve($la . '@example.org') === [] && inbox_user_address(user_load($UA)) === 'u' . $UA . '@post.example.org', 'Mailserver aus: keine <name>@-Adressen, Hauptadresse u<ID>@post');
t(!array_filter(inbox_export_addresses(), fn($a) => strpos($a, '@example.org') !== false) && in_array('u' . $UA . '@post.example.org', inbox_export_addresses(), true) && !in_array('u' . $UX . '@post.example.org', inbox_export_addresses(), true),
    'Liste ohne Mailserver: nur aktive u<ID>@post');
set_setting('mail_domain', 'post.example.org');
t(mail_domain() === '', 'mail_domain = Postfach-Domain wird ignoriert');
set_setting('mail_domain', 'Example.ORG');
t(mail_domain() === 'example.org' && mail_enabled(), 'Mailserver an (Einstellung mail_domain, klein geschrieben)');

// ---------- Adressen ----------
t(inbox_resolve($la . '@example.org') === [$UA] && inbox_resolve(strtoupper($la) . '@EXAMPLE.org') === [$UA] && inbox_resolve('<' . $la . '+shop@example.org>') === [$UA], 'Benutzername → Konto (Groß/klein egal, +Zusatz)');
t(inbox_resolve('u' . $UA . '@post.example.org') === [$UA] && inbox_resolve('u' . $UA . '@example.org') === [] && inbox_resolve($la . '@post.example.org') === [], 'u<ID> nur auf post., Namen nur auf der Hauptdomain');
t(inbox_resolve('niemand' . $sfx . '@example.org') === [] && inbox_resolve($la . '@fremd.org') === [] && inbox_resolve('gesperrt' . $sfx . '@example.org') === [] && inbox_resolve('u' . $UX . '@post.example.org') === [],
    'unbekannt, fremde Domain, gesperrtes Konto → nichts');
t(inbox_username_local('jürgen' . $sfx) === '' && inbox_resolve('jrgen' . $sfx . '@example.org') === [] && inbox_user_address(user_load($UJ)) === 'u' . $UJ . '@post.example.org', 'Umlaut im Namen: nur u<ID>@post');
t(inbox_username_local('.dot' . $sfx) === '' && inbox_username_local('a..b') === '' && inbox_username_local('a+b') === '' && inbox_username_local('-ab') === '' && inbox_username_local('ok.name_1-x') === 'ok.name_1-x',
    'ungeeignete lokale Teile (Punkt am Rand, „..“, „+“, „-“ vorn) abgelehnt');
t(inbox_resolve('info@example.org') === [TEAM_BOXES['info']] && inbox_user_address(user_load($UR)) === 'u' . $UR . '@post.example.org' && inbox_resolve('admin@example.org') === [TEAM_BOXES['admin']] && inbox_resolve('noreply@example.org') === [] && inbox_resolve('mailer-daemon@example.org') === []
    && inbox_resolve('root@example.org') === [] && inbox_resolve('mail@example.org') === [] && inbox_resolve('dmarc@example.org') === [],
    'reservierte Namen gehören nie einem Konto – auch nicht dem Konto „Info“: info/admin → 📮 Team-Postfach, noreply/mailer-daemon/root/mail/dmarc unzustellbar');
t(inbox_resolve('postmaster@example.org') === [TEAM_BOXES['postmaster']] && inbox_resolve('abuse@example.org') === [TEAM_BOXES['abuse']] && inbox_resolve('postmaster@post.example.org') === [TEAM_BOXES['postmaster']], '📮 postmaster/abuse → Team-Postfach (nicht mehr an die Administratoren)');
file_put_contents(INBOX_SUPERUSERS_FILE, "# RootAdmin\n@" . strtoupper($la) . "\n" . $lb . "\nunbekannt\n");
t(inbox_resolve('security@example.org') === [TEAM_BOXES['security']] && inbox_resolve('hostmaster@example.org') === [TEAM_BOXES['hostmaster']] && inbox_resolve('contact+x@example.org') === [TEAM_BOXES['contact']], '📮 RFC 2142 (hostmaster, security) + contact → je ein Team-Postfach, auch mit RootAdmin-Liste');

// ---------- Umbenennen → Alias 90 Tage ----------
$UC = auth_create('carla' . $sfx, 'Test-Passwort-123!', $rid, 'Carla');
$lc = 'carla' . $sfx;
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['carla2' . $sfx, $UC]);
t(inbox_alias_on_rename($UC, $lc, 'carla2' . $sfx, $now) && inbox_resolve($lc . '@example.org', $now) === [$UC] && inbox_resolve('carla2' . $sfx . '@example.org', $now) === [$UC], 'Umbenennen: alter und neuer Name zeigen aufs Konto');
t(inbox_resolve($lc . '@example.org', $now + 89 * 86400) === [$UC] && inbox_resolve($lc . '@example.org', $now + 91 * 86400) === [], 'alter Name gilt 90 Tage, danach unbekannt (Unzustellbar)');
$UN = auth_create($lc, 'Test-Passwort-123!', $rid, 'Neue Carla');
t(inbox_resolve($lc . '@example.org', $now) === [$UC] && inbox_user_address(user_load($UN), $now) === 'u' . $UN . '@post.example.org', 'neues Konto mit dem alten Namen bekommt die Adresse erst nach Ablauf (schützt Passwort-Mails der bisherigen Person)');
t(inbox_resolve($lc . '@example.org', $now + 91 * 86400) === [$UN], '… nach Ablauf gehört sie dem neuen Konto');
t(in_array($lc . '@example.org', inbox_export_addresses($now), true) && in_array('carla2' . $sfx . '@example.org', inbox_export_addresses($now), true) && count(array_keys(inbox_export_addresses($now), $lc . '@example.org')) === 1, 'Liste: Alias und neuer Name, jeder einmal');
t(!inbox_alias_on_rename($UB, $lc, 'bertneu' . $sfx, $now), 'fremder aktiver Alias wird nie übernommen');
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['carla3' . $sfx, $UC]);
inbox_alias_on_rename($UC, 'carla2' . $sfx, 'carla3' . $sfx, $now);
$db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute(['carla2' . $sfx, $UC]);
inbox_alias_on_rename($UC, 'carla3' . $sfx, 'carla2' . $sfx, $now);
$al = array_column(inbox_aliases($UC, $now), 'local');
t(in_array($lc, $al, true) && in_array('carla3' . $sfx, $al, true) && !in_array('carla2' . $sfx, $al, true), 'zurück zum alten Namen: dessen Alias fällt weg, andere bleiben');
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, 'inbox_alias_on_rename($uid, (string)$was[\'username\'], $username)'), 'Admin → Benutzer bearbeiten: Umbenennen legt den Alias an');

// ---------- Liste für Postfix ----------
$ex = inbox_export_addresses($now);
t(in_array($la . '@example.org', $ex, true) && in_array('u' . $UJ . '@post.example.org', $ex, true) && in_array('u' . $UR . '@post.example.org', $ex, true) && in_array('info@example.org', $ex, true), 'Liste enthält Namen + u<ID> (auch für Konten mit reserviertem Namen) + 📮 Team-Adressen');
t(in_array('postmaster@example.org', $ex, true) && in_array('abuse@post.example.org', $ex, true) && !array_diff(['contact@example.org', 'info@example.org', 'support@example.org', 'webmaster@example.org', 'admin@example.org', 'security@example.org'], $ex) && !preg_grep('/^(noreply|no-reply|panel|social|root|mail|dmarc|mailer-daemon)@/', $ex) && !preg_grep('/[^a-z0-9.@_-]/', $ex)
    && !in_array('gesperrt' . $sfx . '@example.org', $ex, true) && !preg_grep('/^jürgen/u', $ex), 'Liste: Sammeladressen ja, reservierte Dienstnamen/gesperrte/ungeeignete nie, nur sichere Zeichen');

// ---------- Zustellung ----------
$cnt = function (int $uid, int $spam = -1) use ($db) { $s = $db->prepare('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ?' . ($spam >= 0 ? ' AND spam = ' . $spam : '')); $s->execute([$uid]); $c = (int)$s->fetchColumn(); $s->closeCursor(); return $c; };
t(inbox_deliver("From: x@fremd.org\nSubject: Hallo Anna\nMessage-ID: <h1@x>\n\nHi", $la . '+news@example.org', $now) === 0 && $cnt($UA) === 1, 'Zustellung an <name>+zusatz@<domain>');
$m = inbox_get($UA, (int)inbox_list($UA)[0]['id']);
t($m['rcpt'] === $la . '+news@example.org' && (int)$m['spam'] === 0 && $m['kind'] === '', 'gespeichert mit Empfangsadresse, kein Spam');
t(inbox_deliver("From: x@fremd.org\nSubject: x\n\nx", 'niemand' . $sfx . '@example.org') === 67 && inbox_deliver("From: x@fremd.org\nSubject: x\n\nx", 'noreply@example.org') === 67, 'unbekannt / reserviert → 67');
$spam = "From: Gewinn <win@spam.example>\nSubject: Sie haben gewonnen\nMessage-ID: <s1@x>\nX-Spam-Status: No, score=0\nX-Spam-Status: Yes, score=9.1\n\nKlick hier";
t(inbox_deliver($spam, $la . '@example.org', $now + 1) === 0 && $cnt($UA, 1) === 1, 'rspamd-Markierung (X-Spam-Status: Yes) → spam = 1; gefälschtes „No“ hebt es nicht auf');
t(inbox_deliver("From: a@b.example\nSubject: y\nX-Spam: yes\n\nx", $la . '@example.org', $now + 2) === 0 && inbox_deliver("From: a@b.example\nSubject: z\nX-Spam: no\n\nx", $la . '@example.org', $now + 3) === 0 && $cnt($UA, 1) === 2 && $cnt($UA, 0) === 2, 'X-Spam: yes → Spam, X-Spam: no → Posteingang');
$c = inbox_counts($UA);
t(count(inbox_list($UA)) === 2 && count(inbox_list($UA, 50, 0, 'spam')) === 2 && $c['n'] === 2 && $c['unread'] === 2 && $c['spam'] === 2 && inbox_unread($UA) === 2, 'Posteingang ohne Spam, Spam-Ordner, ungelesen zählt keinen Spam');
$sid = (int)inbox_list($UA, 50, 0, 'spam')[0]['id'];
t(!inbox_mark_spam($UB, $sid, false) && inbox_mark_spam($UA, $sid, false) && count(inbox_list($UA)) === 3 && inbox_mark_spam($UA, $sid, true) && count(inbox_list($UA)) === 2, 'Spam ↔ Posteingang verschieben (nur eigene)');
t(inbox_mark_all($UA) === 2 && inbox_counts($UA)['spam'] === 2 && (int)$db->query('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ' . $UA . ' AND spam = 1 AND read_at IS NULL')->fetchColumn() === 2, '„Alle gelesen“ lässt Spam ungelesen');
$before = $cnt($UA) + $cnt($UB);
t(inbox_deliver("From: melder@fremd.org\nSubject: Abuse\nMessage-ID: <ab1@x>\n\nBitte prüfen", 'abuse@example.org', $now) === 0 && $cnt($UA) + $cnt($UB) === $before && count(inbox_list(TEAM_BOXES['abuse'])) === 1, '📮 abuse@ → einmal ins Team-Postfach, keine Kopien bei den RootAdmins');
$dsn = "From: MAILER-DAEMON@mail.example.org (Mail Delivery System)\nTo: $la@example.org\nSubject: Undelivered Mail Returned to Sender\nMIME-Version: 1.0\nContent-Type: multipart/report; report-type=delivery-status; boundary=\"B\"\n\n--B\nContent-Type: text/plain\n\nIhre Nachricht konnte nicht zugestellt werden.\n--B\nContent-Type: message/delivery-status\n\nReporting-MTA: dns; mail.example.org\n\nFinal-Recipient: rfc822; weg@fremd.org\nAction: failed\nStatus: 5.1.1\n--B\nContent-Type: message/rfc822\n\nSubject: Original\n\ngeheim\n--B--\n";
t(inbox_deliver($dsn, $la . '@example.org', $now + 5) === 0, 'Unzustellbar-Meldung (Bounce) an die Absender-Adresse zugestellt');
$bm = null; foreach (inbox_list($UA) as $r) if ($r['kind'] === 'bounce') $bm = inbox_get($UA, (int)$r['id']);
t($bm && str_contains($bm['body_text'], 'nicht zugestellt') && str_contains($bm['body_text'], 'Status: 5.1.1') && !str_contains($bm['body_text'], 'geheim') && (int)$bm['spam'] === 0, 'Bounce: kind=bounce, Zustellbericht lesbar, Original nicht gespeichert');

// ---------- Schreiben: Rechte ----------
$ok = fn($u) => mail_send_denied(user_load($u), $now) === '';
t($ok($UA) && $ok($UADM) && !$ok($UB) && str_contains(mail_send_denied(user_load($UB), $now), 'mail.send'), 'Schreiben nur mit Recht mail.send (Administratoren haben alle Rechte)');
$UNEW = auth_create('neu' . $sfx, 'Test-Passwort-123!', $rsend, 'Neu');
t(str_contains(mail_send_denied(user_load($UNEW), $now), 'nach 3 Tagen') && mail_send_denied(user_load($UNEW), $now + 4 * 86400) === '', 'neues Konto erst nach 3 Tagen (auch mit Recht)');
t(str_contains(mail_send_denied(['id' => $UX], $now), 'gesperrt') && str_contains(mail_send_denied(user_load($UA) + ['preview' => 3], $now), 'Ansicht als Rolle'), 'gesperrtes Konto / „Ansicht als Rolle“ → nein');
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', $now - 60), $UJ]);
t(str_contains(mail_send_denied(user_load($UJ), $now), 'abgelaufen'), 'abgelaufenes Konto → nein');
set_setting('mail_domain', '');
t(str_contains(mail_send_denied(user_load($UA), $now), 'Mailserver ist aus'), 'Mailserver aus → nein');
set_setting('mail_domain', 'example.org');

// ---------- Schreiben: Inhalt ----------
$sent = [];
$tr = function (string $from, array $rcpts, string $raw) use (&$sent) { $sent[] = [$from, $rcpts, $raw]; return [true, 'ok']; };
$err = function (callable $f) { try { $f(); return ''; } catch (InboxError $e) { return $e->getMessage(); } };
$id = mail_send(user_load($UA), 'ziel@fremd.org, Zwei@Fremd.ORG; ziel@fremd.org', "Grüße\r\nBcc: opfer@x.example", "Hallo\n.\nZeile", 0, $tr, $now);
[$from, $rc, $raw] = $sent[0];
[$hd] = explode("\n\n", $raw, 2);
t($id > 0 && $from === $la . '@example.org' && $rc === ['ziel@fremd.org', 'Zwei@fremd.org'], 'Absender = eigene Adresse, Empfänger geprüft, doppelte zusammengefasst');
t(!preg_match('/^Bcc:/mi', $hd) && preg_match_all('/^Subject:/mi', $hd) === 1 && str_contains($hd, 'Subject: =?UTF-8?B?') && str_contains(base64_decode(preg_replace('/^.*=\?UTF-8\?B\?([^?]*)\?=.*$/s', '$1', explode("\n", substr($hd, strpos($hd, 'Subject:')))[0])), 'Bcc'), 'Header-Injection im Betreff: CR/LF wird Leerzeichen, kein zusätzlicher Bcc-Kopf');
t(preg_match('/^From: =\?UTF-8\?B\?/m', $hd) === 1 && str_contains($hd, '<' . $la . '@example.org>') && preg_match('/^Message-ID: <[0-9a-f]{24}\.\d+@example\.org>$/m', $hd) === 1 && str_contains($hd, 'Content-Transfer-Encoding: quoted-printable'), 'From mit kodiertem Anzeigenamen, eigene Message-ID, quoted-printable');
$s1 = mail_build('a@example.org', 'Bob "the" \\ X', ['c@d.org'], 'Plain', 'x', '', $now)[1];
t(str_contains($s1, 'From: "Bob \"the\" \\\\ X" <a@example.org>'), 'ASCII-Anzeigename als quoted-string mit Maskierung');
$s2 = mail_build('a@example.org', "Eve\r\nBcc: opfer@x.example\r\n", ['c@d.org'], "S\nX-Evil: 1", "x", "<bad>\r\nX: y", $now)[1];
[$h2] = explode("\n\n", $s2, 2);
t(!preg_match('/^(Bcc|X-Evil|X):/mi', $h2) && !str_contains($h2, 'In-Reply-To') && preg_match_all('/^From:/m', $h2) === 1, 'Header-Injection im Anzeigenamen, Betreff und in der Antwort-Kennung wirkungslos');
t(str_contains($err(fn() => mail_send(user_load($UA), "ziel@fremd.org\r\nBcc: opfer@x.example", 'x', 'y', 0, $tr, $now)), 'Zeilenumbruch') && str_contains($err(fn() => mail_send(user_load($UA), 'Opfer <o@x.example>', 'x', 'y', 0, $tr, $now)), 'Ungültige')
    && str_contains($err(fn() => mail_send(user_load($UA), '-oQ/tmp@x.example', 'x', 'y', 0, $tr, $now)), 'Ungültige') && str_contains($err(fn() => mail_send(user_load($UA), 'kein-at', 'x', 'y', 0, $tr, $now)), 'Ungültige') && count($sent) === 1,
    'Empfänger mit Zeilenumbruch, Namen/Klammern, Option („-…“) oder ohne @ abgelehnt – nichts gesendet');
$eleven = implode(',', array_map(fn($i) => "r$i@fremd.org", range(1, 11)));
t(str_contains($err(fn() => mail_send(user_load($UA), $eleven, 'x', 'y', 0, $tr, $now)), 'Höchstens 10') && count($sent) === 1, 'mehr als 10 Empfänger je Mail abgelehnt');
t(str_contains($err(fn() => mail_send(user_load($UB), 'ziel@fremd.org', 'x', 'y', 0, $tr, $now)), 'mail.send') && str_contains($err(fn() => mail_send(['id' => $UX], 'ziel@fremd.org', 'x', 'y', 0, $tr, $now)), 'gesperrt') && count($sent) === 1, 'ohne Recht / gesperrt: nichts gesendet');
// Antwort
$orig = (int)inbox_list($UA)[count(inbox_list($UA)) - 1]['id'];
$origRow = inbox_get($UA, $orig);
mail_send(user_load($UA), 'x@fremd.org', 'Re: Hallo', 'Antwort', $orig, $tr, $now);
t($origRow['message_id'] !== '' && str_contains($sent[1][2], 'In-Reply-To: <' . $origRow['message_id'] . '>') && str_contains($sent[1][2], 'References: <'), 'Antwort setzt In-Reply-To/References');
$bOwn = auth_create('dora' . $sfx, 'Test-Passwort-123!', $rsend, 'Dora'); $db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([$old, $bOwn]);
t(str_contains($err(fn() => mail_send(user_load($bOwn), 'x@fremd.org', 'Re', 'x', $orig, $tr, $now)), 'gibt es nicht') && count($sent) === 2, 'Antwort auf eine fremde Mail-ID abgelehnt');
// Tagesgrenze (zählt Empfänger, auch nach Löschen)
t(mail_sent_today($UA, $now) === 3, 'Tageszähler: Empfänger der letzten 24 h (' . mail_sent_today($UA, $now) . ')');
foreach (mail_sent_list($UA) as $r) mail_sent_delete($UA, (int)$r['id'], $now);
t(mail_sent_list($UA) === [] && mail_sent_today($UA, $now) === 3, 'Löschen leert „Gesendet“, Tagesgrenze zählt weiter');
$db->prepare('INSERT INTO inbox_sent (user_id, sent_at, rcpt_count, status) VALUES (?, ?, ?, ?)')->execute([$UA, $now - 100, 45, 'sent']);
t(str_contains($err(fn() => mail_send(user_load($UA), 'a@fremd.org, b@fremd.org, c@fremd.org', 'x', 'y', 0, $tr, $now)), 'Tagesgrenze') && count($sent) === 2, 'Tagesgrenze 50 Empfänger: 48 + 3 abgelehnt');
t(mail_send(user_load($UA), 'a@fremd.org, b@fremd.org', 'x', 'y', 0, $tr, $now) > 0 && mail_sent_today($UA, $now) === 50 && mail_sent_today($UA, $now + 86401) === 0, '… 48 + 2 = 50 geht, nach 24 h wieder frei');
// fehlgeschlagene Übergabe
$bad = fn($f, $r, $raw) => [false, 'kaputt'];
t(str_contains($err(fn() => mail_send(user_load($bOwn), 'x@fremd.org', 'x', 'y', 0, $bad, $now)), 'nicht angenommen') && mail_sent_list($bOwn)[0]['status'] === 'failed' && mail_sent_today($bOwn, $now) === 1, 'Postfix nimmt nicht an → Fehler, Status „failed“, zählt zur Grenze');
t(mail_sent_get($UB, (int)mail_sent_list($bOwn)[0]['id']) === null && !mail_sent_delete($UB, (int)mail_sent_list($bOwn)[0]['id']), 'gesendete Mails nur für das eigene Konto');
$aud = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Postfach: Mail gesendet'")->fetchColumn();
$audd = (string)$db->query("SELECT detail FROM audit_log WHERE action = 'Postfach: Mail gesendet' ORDER BY id DESC LIMIT 1")->fetchColumn();
t($aud === 3 && str_contains($audd, '2 Empfänger (fremd.org)') && !str_contains($audd, 'a@fremd.org'), 'Protokoll: jede gesendete Mail, nur Zahl + Domains (keine Adressen)');
// echtes sendmail-Programm (Attrappe): Argumente als Liste, „--“ vor den Empfängern
[$okT, $info] = mail_transport_sendmail($la . '@example.org', ['z@fremd.org'], "Subject: t\n\nx\n");
$args = (array)@file($tmp . '/sm.args', FILE_IGNORE_NEW_LINES);
t($okT && $args === ['-i', '-f', $la . '@example.org', '--', 'z@fremd.org'] && str_contains((string)@file_get_contents($tmp . '/sm.eml'), 'Subject: t'), 'Übergabe an sendmail: -i -f <eigene Adresse> -- <Empfänger>, ohne Shell');
$st = mail_stats($now + 10);
t($st['spam'] >= 2 && $st['bounce'] === 1 && $st['sent'] >= 5, 'Admin-Zahlen (24 h): Spam, Bounces, angeschriebene Empfänger');
t(str_contains(inbox_cleanup($now + 200 * 86400), 'abgelaufene Alias') && (int)$db->query('SELECT COUNT(*) FROM inbox_alias')->fetchColumn() === 0 && (int)$db->query('SELECT COUNT(*) FROM inbox_sent')->fetchColumn() === 0, 'Aufräumen: abgelaufene Aliasse und alte gesendete weg');

// ---------- Zustell-Skript (eigener Prozess, wie von Postfix/dem Root-Script aufgerufen) ----------
$pre = $tmp . '/prepend.php';
file_put_contents($pre, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("INBOX_SUPERUSERS_FILE", ' . var_export(INBOX_SUPERUSERS_FILE, true) . '); ' . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : ''));
$run = function (string $arg, string $in = '') use ($pre, $root): array {
    $p = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $pre, '-d', 'display_errors=stderr', $root . '/tools/inbox-deliver.php', $arg], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $in); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
    return [proc_close($p), $out];
};
[$c1, $o1] = $run('--export-addresses');
$lines = array_filter(explode("\n", $o1));
t($c1 === 0 && in_array($la . '@example.org OK', $lines, true) && !preg_grep('/^(?![a-z0-9._-]+@[a-z0-9.-]+ OK$)/', $lines), '--export-addresses: nur Zeilen „adresse OK“');
[$c2] = $run('--set-mail-domain=kaputt domain'); [$c3] = $run('--set-mail-domain=post.example.org');
t($c2 === 64 && $c3 === 64 && setting('mail_domain', '') === 'example.org', '--set-mail-domain: ungültig / Postfach-Domain abgelehnt');
[$c4] = $run('--set-mail-domain=');
t($c4 === 0 && (setting('mail_domain', 'x') === '' || ($db->query("SELECT value FROM settings WHERE " . (db_is_mysql() ? '`key`' : 'key') . " = 'mail_domain'")->fetchColumn() === '')), '--set-mail-domain= (leer) schaltet die Adressen aus');
set_setting('mail_domain', 'example.org');
[$c5, $o5] = $run($la . '@example.org', "From: p@fremd.org\nSubject: Pipe\nMessage-ID: <p2@x>\n\nx");
[$c6, $o6] = $run('noreply@example.org', "Subject: x\n\nx");
t($c5 === 0 && $c6 === 67 && str_contains($o6, '5.1.1'), 'Pipe: <name>@<domain> zugestellt, reservierter Name → 67');

// ---------- postfach.php über HTTP ----------
$db->prepare('UPDATE users SET expires_at = NULL WHERE id = ?')->execute([$UJ]);
file_put_contents($tmp . '/cfg.json', json_encode(db_is_mysql() ? db_config() : null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("INBOX_SUPERUSERS_FILE", ' . var_export(INBOX_SUPERUSERS_FILE, true) . '); define("MAIL_SENDMAIL", ' . var_export($fake, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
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
@unlink($tmp . '/sm.eml');
inbox_deliver("From: Gewinn <win@spam.example>\nSubject: Spam fuer HTTP\nX-Spam-Status: Yes, score=12\n\nKlick", $la . '@example.org');
try {
    $jarA = $tmp . '/jarA'; req('/__testlogin/' . $bOwn, $jarA);
    $r = req('/postfach.php', $jarA);
    t($r['code'] === 200 && str_contains($r['body'], 'dora' . $sfx . '@example.org') && str_contains($r['body'], 'u' . $bOwn . '@post.example.org') && str_contains($r['body'], '?ordner=spam') && str_contains($r['body'], '?neu=1'), 'HTTP: Hauptadresse + feste Adresse, Ordner Spam/Gesendet, „Neue Nachricht“');
    $r = req('/postfach.php?neu=1', $jarA);
    t($r['code'] === 200 && str_contains($r['body'], 'name="to"') && str_contains($r['body'], 'value="send"') && preg_match('/pf-card sz-m" aria-labelledby="pf-new"/', $r['body']) && !preg_match('/\son[a-z]+="/i', $r['body']), 'HTTP: Schreiben-Formular im Raster, ohne Inline-Handler');
    $r = req('/postfach.php', $jarA, ['action' => 'send', 'to' => 'ziel@fremd.org', 'subject' => "Test\r\nBcc: x@y.example", 'body' => 'Hallo Welt']);
    $eml = (string)@file_get_contents($tmp . '/sm.eml');
    t($r['code'] === 302 && str_contains($r['head'], 'ordner=gesendet') && str_contains($eml, 'dora' . $sfx . '@example.org>') && !preg_match('/^Bcc:/mi', $eml) && in_array('ziel@fremd.org', (array)@file($tmp . '/sm.args', FILE_IGNORE_NEW_LINES), true), 'HTTP: Senden über sendmail (Attrappe), eigener Absender, keine Injection');
    $r = req('/postfach.php?ordner=gesendet', $jarA);
    t(str_contains($r['body'], 'An: ziel@fremd.org') && str_contains($r['body'], 'Heute noch'), 'HTTP: „Gesendet“ zeigt die Mail und die Tagesgrenze');
    $r = req('/postfach.php', $jarA, ['action' => 'send', 'to' => $eleven, 'subject' => 'x', 'body' => 'y']);
    $r2 = req('/postfach.php?neu=1', $jarA);
    t($r['code'] === 302 && str_contains($r['head'], 'neu=1') && str_contains($r2['body'], 'Höchstens 10') && str_contains($r2['body'], 'r11@fremd.org'), 'HTTP: Fehler zeigt den Grund und behält den Entwurf');
    $jarB = $tmp . '/jarB'; req('/__testlogin/' . $UB, $jarB);
    @unlink($tmp . '/sm.eml');
    $r = req('/postfach.php', $jarB, ['action' => 'send', 'to' => 'ziel@fremd.org', 'subject' => 'x', 'body' => 'y']);
    $r2 = req('/postfach.php', $jarB);
    t(!is_file($tmp . '/sm.eml') && str_contains($r2['body'], 'mail.send') && !str_contains($r2['body'], '?neu=1'), 'HTTP: ohne Recht kein Senden, Hinweis statt „Neue Nachricht“');
    $sp = (int)inbox_list($UA, 50, 0, 'spam')[0]['id'];
    $r = req('/postfach.php?id=' . $sp, $jarB);
    t(str_contains($r['body'], 'gibt es nicht'), 'HTTP: fremde Spam-Mail nicht lesbar');
    $jarU = $tmp . '/jarU'; req('/__testlogin/' . $UA, $jarU);
    $r = req('/postfach.php?id=' . $sp, $jarU);
    t(str_contains($r['body'], 'Vom Spamfilter markiert') && str_contains($r['body'], 'value="nospam"') && str_contains($r['body'], 'aria-current="page">Spam'), 'HTTP: Spam-Mail mit Warnung und „Kein Spam“');
} finally { proc_terminate($proc); proc_close($proc); }
$log = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/PHP (Warning|Fatal|Notice|Deprecated)/', $log), 'HTTP: keine PHP-Warnungen' . (preg_match('/PHP (Warning|Fatal|Notice|Deprecated)[^\n]*/', $log, $mm) ? ' – ' . $mm[0] : ''));

// ---------- Admin-Karte + Server-Aufträge ----------
require_once $root . '/inc/admin/mail_card.php';
t(sv_mail_card(null) === '', 'Karte: ohne Stand vom Agent keine Karte');
$btn = fn($do, $label, $confirm = '', $arg = '') => '<button data-do="' . $do . '" data-arg="' . $arg . '">' . $label . '</button>';
$h = sv_mail_card(['on' => false, 'domain' => 'example.org'], $btn);
t(str_contains($h, '● aus') && str_contains($h, 'data-do="mail_server" data-arg="an"') && str_contains($h, 'ghostnode mail dns') && str_contains($h, 'sz-m'), 'Karte aus: Hinweis MX/DNS, Knopf „einschalten“ (Auftrag mail_server an)');
$h = sv_mail_card(['on' => true, 'domain' => 'example.org', 'relay' => false, 'tls' => true, 'dkim' => true, 'dkim_selector' => 'gn2026', 'postfix' => true, 'rspamd' => false, 'queue' => 3,
    'last24' => ['in' => 5, 'out' => 2, 'rejected' => 9, 'bounced' => 1], 'dns' => ['mx' => 'ok', 'spf' => 'falsch', 'dkim' => 'fehlt'], 'dns_time' => $now], $btn, ['in' => 4, 'spam' => 2, 'sent' => 7, 'bounce' => 1]);
t(str_contains($h, '● an') && str_contains($h, 'Selektor gn2026') && str_contains($h, '3 Mail(s)') && str_contains($h, '5 an, 2 raus, 9 abgewiesen, 1 unzustellbar') && str_contains($h, '2 als Spam markiert')
    && str_contains($h, '>passt</b>') && str_contains($h, '>stimmt nicht</b>') && str_contains($h, '>fehlt</b>') && str_contains($h, 'data-arg="aus"') && str_contains($h, 'nicht prüfen'), 'Karte an: Dienste, Warteschlange, 24 h, DNS-Prüfung, Knopf „ausschalten“');
$h = sv_mail_card(['on' => true, 'domain' => '<script>x</script>', 'dkim_selector' => '"><b>', 'queue' => '<i>'], null);
t(!str_contains($h, '<script>') && !str_contains($h, '"><b>') && !str_contains($h, '<i>') && !str_contains($h, 'data-do'), 'Karte: fremde Werte maskiert, ohne RootAdmin kein Knopf');
$tab = (string)file_get_contents($root . '/inc/admin/server_tab.php');
t(str_contains($tab, "'logs', 'mail_server', 'pel_local_login'") && str_contains($tab, "case 'mail_server': return in_array(\$arg, ['an', 'aus'], true);") && str_contains($tab, "sv_mail_card(\$s['mail'] ?? null, \$btn, \$mstats)"), 'Server-Bereich: Auftrag mail_server nur mit an|aus, Karte eingebunden');
require_once $root . '/inc/admin/server_tab.php';
t(sv_arg_ok('mail_server', 'an') && sv_arg_ok('mail_server', 'aus') && !sv_arg_ok('mail_server', 'an; reboot') && !sv_arg_ok('mail_server', ''), 'sv_arg_ok: mail_server an|aus, sonst nichts');
$page = (string)file_get_contents($root . '/postfach.php');
t(str_contains($page, 'mail_send($me,') && !preg_match('/\son[a-z]+="/i', $page) && !preg_match('/<script>/i', $page) && preg_match_all('/guard_post\(\)/', $page) === 1, 'postfach.php: Senden nur über mail_send, keine Inline-Skripte');

// 👑 RootAdmin: kein 10er-/50er-Limit, nur die technische Obergrenze (100 je Mail)
$rc = fn(int $k) => implode(',', array_map(fn($i) => "r$i@fremd.org", range(1, $k)));
t(mail_unlimited(user_load($UADM)) && !mail_unlimited(user_load($UA)) && !mail_unlimited(['preview' => 1] + user_load($UADM)), 'mail_unlimited: nur RootAdmin, nie bei „Ansicht als Rolle“');
t($err(fn() => mail_send(user_load($UADM), $eleven, 'x', 'y', 0, $tr, $now)) === '' && $err(fn() => mail_send(user_load($UADM), $rc(60), 'x', 'y', 0, $tr, $now)) === '', 'RootAdmin: 11 und 60 Empfänger ok');
t(str_contains($err(fn() => mail_send(user_load($UADM), $rc(101), 'x', 'y', 0, $tr, $now)), 'Höchstens 100') && $err(fn() => mail_send(user_load($UADM), $rc(100), 'x', 'y', 0, $tr, $now)) === '', 'RootAdmin: 101 Empfänger abgelehnt, 100 ok');
t(mail_sent_today($UADM, $now) > MAIL_DAILY_CAP && $err(fn() => mail_send(user_load($UADM), 'noch@fremd.org', 'x', 'y', 0, $tr, $now)) === '', 'RootAdmin: weitere Mail nach über 50 Empfängern am Tag ok');
t($err(fn() => mail_send(['preview' => 1] + user_load($UADM), $eleven, 'x', 'y', 0, $tr, $now)) !== '', 'RootAdmin in „Ansicht als Rolle“: kein Senden');
t(str_contains($err(fn() => mail_send(user_load($UA), $eleven, 'x', 'y', 0, $tr, $now)), 'Höchstens 10'), 'normales Konto: Grenze 10 unverändert');
t(str_contains($err(fn() => mail_parse_rcpts($rc(11))), 'Höchstens 10') && count(mail_parse_rcpts($rc(11), MAIL_MAX_RCPT_ROOT)) === 11, 'mail_parse_rcpts: Standard 10, mit Obergrenze wählbar');
// 👑 RootAdmin mit normaler Rolle und neuem Konto: keine 3-Tage-Wartezeit (Hauptregel „keine Limits“); in der Vorschau nie
$URN = auth_create('neuroot' . $sfx, 'Test-Passwort-123!', $rid, 'Neu-Root');   // Rolle ohne mail.send, keine Systemrolle, Konto von heute
file_put_contents(SV_SUPERUSERS_FILE, '@chef' . $sfx . "\n@neuroot" . $sfx . "\n");
t(mail_unlimited(user_load($URN)) && empty(user_load($URN)['role_is_system']) && mail_send_denied(user_load($URN), $now) === '', 'RootAdmin ohne Systemrolle: neues Konto schreibt sofort');
t(mail_send_denied(['preview' => 1] + user_load($URN), $now) !== '', 'RootAdmin ohne Systemrolle in „Ansicht als Rolle“: kein Senden');
file_put_contents(SV_SUPERUSERS_FILE, '@chef' . $sfx . "\n");
t(mail_send_denied(user_load($URN), $now) !== '', 'ohne RootAdmin-Eintrag: neues Konto ohne Recht darf nicht schreiben');

echo "\n" . ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
