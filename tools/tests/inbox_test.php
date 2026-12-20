<?php
/**
 * Tests für das interne Postfach (inc/modules/inbox.php, tools/inbox-deliver.php, postfach.php, widgets/postfach):
 * MIME-Parser (plain, multipart, quoted-printable, base64, RFC 2047, Umlaute, Zeichensätze), HTML-Bereinigung, Zustellung
 * (unbekanntes Konto → 67, zu groß → 65, doppelt), Obergrenzen, Aufbewahrung, Zugriff nur auf eigene Mails, OIDC-Ersatzadresse.
 * Nur Testdaten (Wegwerf-Ordner, Test-Konten) – keine echten Mails, kein Postfix.
 *   php tools/tests/inbox_test.php                 (SQLite)
 *   php my.php tools/tests/inbox_test.php          (gleiche Tests gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gninbox-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/postfach.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/modules/inbox.php';
require __DIR__ . '/../../inc/core/tasks.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$root = dirname(__DIR__, 2);

// ---------- Migration ----------
$cols = db_columns($db, 'inbox_mail');
t(!array_diff(['id', 'user_id', 'from_addr', 'from_name', 'subject', 'body_text', 'body_html_sanitized', 'received', 'read_at', 'deleted_at', 'size', 'message_id', 'attachments'], $cols)
    && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 4, 'Migration 4: Tabelle inbox_mail mit allen Spalten (' . $engine . ')');

// ---------- Adresse ----------
t(inbox_domain() === 'post.site.test', 'Domain ohne Einstellung: post.<Host der Webseite>');
set_setting('site_url', 'https://www.site.test');
t(inbox_domain() === 'post.site.test', 'Domain aus site_url (ohne www.)');
set_setting('inbox_domain', 'post.example.org');
t(inbox_domain() === 'post.example.org' && inbox_address(42) === 'u42@post.example.org', 'Einstellung inbox_domain (vom Root-Script) gilt, Adresse u<ID>@post.<domain>');
set_setting('inbox_domain', 'kaputt domain');
t(inbox_domain() === 'post.site.test', 'ungültige Einstellung wird ignoriert');
set_setting('inbox_domain', 'post.example.org');
t(inbox_recipient_uid('u42@post.example.org') === 42 && inbox_recipient_uid('U42+panel@POST.example.org') === 42 && inbox_recipient_uid('<u7@post.example.org>') === 7 && inbox_recipient_uid('u42') === 42,
    'Empfänger: u<ID>, Groß/klein egal, +Zusatz erlaubt');
t(inbox_recipient_uid('u42@post.anders.org') === 0 && inbox_recipient_uid('admin@post.example.org') === 0 && inbox_recipient_uid('u0@post.example.org') === 0 && inbox_recipient_uid('u4x@post.example.org') === 0,
    'Empfänger: fremde Domain, Namen, u0, Unsinn → kein Konto');

// ---------- OIDC: Ersatzadresse ----------
t(oidc_email(['id' => 9, 'email' => '']) === 'u9@post.example.org' && oidc_email(['id' => 9, 'email' => 'kein-mail']) === 'u9@post.example.org' && oidc_email(['id' => 9, 'email' => 'anna@example.org']) === 'anna@example.org',
    'OIDC: ohne gültige E-Mail die interne Adresse (nicht mehr .invalid), eigene E-Mail bleibt');

// ---------- MIME ----------
$p = inbox_parse("From: Panel <panel@example.org>\r\nSubject: Hallo\r\nMessage-ID: <abc@x>\r\n\r\nZeile 1\r\nZeile 2\r\n");
t($p['from_addr'] === 'panel@example.org' && $p['from_name'] === 'Panel' && $p['subject'] === 'Hallo' && $p['message_id'] === 'abc@x' && $p['text'] === "Zeile 1\nZeile 2" && $p['html'] === '' && $p['attachments'] === 0, 'einfache Text-Mail (CRLF)');
$p = inbox_parse("From: =?UTF-8?B?R8O8bnRlciBNw7xsbGVy?= <g@example.org>\nSubject: =?utf-8?Q?Gr=C3=BC=C3=9Fe_aus?= =?utf-8?Q?_K=C3=B6ln?=\n =?ISO-8859-1?Q?_=FCber_alles?=\nContent-Type: text/plain; charset=utf-8\nContent-Transfer-Encoding: quoted-printable\n\nSch=C3=B6ne=\n Gr=C3=BC=C3=9Fe =E2=82=AC\n");
t($p['from_name'] === 'Günter Müller' && $p['subject'] === 'Grüße aus Köln über alles', 'RFC 2047: B und Q, mehrere Wörter, Faltung, verschiedene Zeichensätze (' . $p['subject'] . ')');
t($p['text'] === 'Schöne Grüße €', 'quoted-printable mit weichem Umbruch und Umlauten');
$p = inbox_parse("From: x@example.org\nContent-Type: text/plain; charset=\"iso-8859-1\"\nContent-Transfer-Encoding: base64\n\n" . chunk_split(base64_encode("Gr\xFC\xDFe aus M\xFCnchen"), 8, "\n"));
t($p['text'] === 'Grüße aus München', 'base64 + ISO-8859-1 → UTF-8');
$p = inbox_parse("From: x@example.org\nContent-Type: text/plain; charset=windows-1252\n\nPreis 5\x80 \x84Zitat\x93");
t($p['text'] === 'Preis 5€ „Zitat“', 'Windows-1252 (€, Anführungszeichen)');
$p = inbox_parse("From: x@example.org\nContent-Type: text/plain; charset=utf-8\n\nKaputt \xC3 hier");
t(mb_check_encoding($p['text'], 'UTF-8') && str_contains($p['text'], 'Kaputt'), 'ungültiges UTF-8 wird gültiger Text');
$alt = "From: \"Mastodon\" <social@example.org>\nSubject: Bitte bestätigen\nMIME-Version: 1.0\nContent-Type: multipart/alternative; boundary=\"b1\"\n\nVorspann\n--b1\nContent-Type: text/plain; charset=UTF-8\nContent-Transfer-Encoding: 8bit\n\nBitte bestätige dein Konto: https://social.example.org/c/1\n--b1\nContent-Type: text/html; charset=UTF-8\nContent-Transfer-Encoding: quoted-printable\n\n<p>Bitte <b>best=C3=A4tige</b> <a href=3D\"https://social.example.org/c/1\">hier</a></p><img src=3D\"https://tracker.example/p.gif\">\n--b1--\nNachspann\n";
$p = inbox_parse($alt);
t($p['from_name'] === 'Mastodon' && $p['subject'] === 'Bitte bestätigen' && $p['text'] === 'Bitte bestätige dein Konto: https://social.example.org/c/1' && str_contains($p['html'], '<b>bestätige</b>') && !str_contains($p['text'], 'Vorspann') && !str_contains($p['text'], 'Nachspann'),
    'multipart/alternative: Text + HTML, Vor-/Nachspann weg');
$mixed = "From: a@example.org\nContent-Type: multipart/mixed; boundary=outer\n\n--outer\nContent-Type: multipart/alternative; boundary=inner\n\n--inner\nContent-Type: text/plain\n\nNur Text\n--inner\nContent-Type: text/html\n\n<p>Nur <i>HTML</i></p>\n--inner--\n--outer\nContent-Type: application/pdf; name=\"rechnung.pdf\"\nContent-Disposition: attachment; filename=\"rechnung.pdf\"\nContent-Transfer-Encoding: base64\n\nJVBERi0xLjQK\n--outer\nContent-Type: text/plain\nContent-Disposition: attachment; filename*=UTF-8''notiz%C3%BC.txt\n\ngeheim\n--outer--\n";
$p = inbox_parse($mixed);
t($p['text'] === 'Nur Text' && str_contains($p['html'], '<i>HTML</i>') && $p['attachments'] === 2 && !str_contains($p['text'], 'geheim') && !str_contains($p['text'], 'JVBER'), 'multipart/mixed verschachtelt: Anhänge (auch Text-Anhang, RFC 2231) gezählt, nicht gespeichert');
$deep = "From: a@example.org\nContent-Type: multipart/mixed; boundary=d0\n\n"; for ($i = 1; $i <= 15; $i++) $deep .= "--d" . ($i - 1) . "\nContent-Type: multipart/mixed; boundary=d$i\n\n"; $deep .= "--d15\nContent-Type: text/plain\n\ntief\n";
$p = inbox_parse($deep);
t($p['text'] === '' && $p['attachments'] >= 1, 'zu tief verschachtelt: abgebrochen (keine Endlosschleife)');
t(inbox_parse("From: x@example.org\nContent-Type: multipart/mixed\n\nohne Grenze")['attachments'] === 1 && inbox_parse('')['text'] === '', 'multipart ohne boundary / leere Mail ohne Fehler');

// ---------- HTML bereinigen ----------
$evil = '<div onclick="alert(1)" style="background:url(https://t.example/x)"><script>alert(1)</script><style>body{display:none}</style>Hallo <b onmouseover="x()">Welt</b>'
    . '<a href="javascript:alert(1)">böse</a> <a href=" JaVaScRiPt:alert(2)">auch</a> <a href="https://ok.example/p?a=1&b=2" onclick="y()">gut</a> <a href="data:text/html,x">data</a>'
    . '<img src="https://tracker.example/p.gif" alt="Logo" onerror="z()"><img src="cid:abc"><iframe src="https://x.example"></iframe><svg><script>a()</script></svg>'
    . '<form action="https://x"><input name="pw"></form><table><tr><td colspan="2" style="x">Zelle</td></tr></table><!-- kommentar --><p>Ende</p></div>';
$s = inbox_html_sanitize($evil);
t(!preg_match('/<script|<style|<iframe|<svg|<form|<input|<img/i', $s), 'Bereinigung: script/style/iframe/svg/form/input/img entfernt');
t(!preg_match('/\son\w+\s*=|style=|javascript:|data:text|tracker\.example|kommentar/i', $s), 'Bereinigung: on*-Attribute, style, javascript:/data:-Links, fremde Bilder, Kommentare weg');
t(str_contains($s, '<b>Welt</b>') && str_contains($s, '<a href="https://ok.example/p?a=1&amp;b=2" target="_blank" rel="noopener noreferrer nofollow">gut</a>') && str_contains($s, '[Bild entfernt: Logo]') && str_contains($s, 'böse') && str_contains($s, '<td colspan="2">Zelle</td>') && str_contains($s, '<p>Ende</p>'),
    'Bereinigung: erlaubte Tags/Links bleiben, Bilder als Platzhalter, Text der bösen Links bleibt');
t(inbox_html_sanitize('<p>&lt;script&gt;x&lt;/script&gt; "q" \'a\'</p>') === '<p>&lt;script&gt;x&lt;/script&gt; &quot;q&quot; &apos;a&apos;</p>', 'Bereinigung: Text bleibt maskiert (keine Wiederherstellung von Tags)');
t(inbox_html_sanitize('<scr<script>ipt>alert(1)</script>') !== '' && !str_contains(inbox_html_sanitize('<scr<script>ipt>alert(1)</script>'), '<script'), 'Bereinigung: verschachtelte Tricks ergeben keinen Skript-Tag');
t(inbox_html_sanitize('') === '' && inbox_html_text('<p>Eins</p><p>Zwei<br>Drei</p><script>x</script>') === "Eins\nZwei\nDrei", 'HTML → Text für Mails ohne Textteil (ohne Skripte)');

// ---------- Zustellung ----------
$mkrole = function () use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['InbT' . bin2hex(random_bytes(3))]); return (int)$db->lastInsertId(); };
$rid = $mkrole();
$UA = auth_create('ina' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $rid, 'Anna');
$UB = auth_create('inb' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $rid, 'Bert');
$UX = auth_create('inx' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $rid, 'Gesperrt');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UX]);
$cntA = fn() => (int)(function () use ($db, $UA) { $s = $db->prepare('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ?'); $s->execute([$UA]); $c = $s->fetchColumn(); $s->closeCursor(); return $c; })();
t(inbox_deliver($alt, 'u999999@post.example.org') === 67 && inbox_deliver($alt, 'admin@post.example.org') === 67 && inbox_deliver($alt, 'u' . $UX . '@post.example.org') === 67 && inbox_deliver($alt, 'u' . $UA . '@post.anders.org') === 67,
    'Zustellung: unbekanntes/gesperrtes Konto, Name statt ID, fremde Domain → 67 (EX_NOUSER)');
t(inbox_deliver(str_repeat('x', INBOX_MAX_BYTES + 1), 'u' . $UA . '@post.example.org') === 65 && $cntA() === 0, 'Zustellung: über 10 MB → 65, nichts gespeichert');
$now = time();
t(inbox_deliver($alt . '', 'u' . $UA . '@post.example.org', $now) === 0 && $cntA() === 1, 'Zustellung: gültige Mail gespeichert (0)');
$dupMail = "Message-ID: <same@x>\nFrom: a@example.org\nSubject: Doppelt\n\nx";
t(inbox_deliver($dupMail, 'u' . $UA . '@post.example.org', $now) === 0 && inbox_deliver($dupMail, 'u' . $UA . '+x@post.example.org', $now) === 0 && $cntA() === 2, 'Zustellung: gleiche Message-ID nur einmal (Wiederholung durch Postfix)');
inbox_deliver($mixed, 'u' . $UA . '@post.example.org', $now + 1);
$l = inbox_list($UA);
$m0 = inbox_get($UA, (int)$l[0]['id']);
t(count($l) === 3 && $m0['attachments'] == 2 && str_contains($m0['body_text'], 'Anhang/Anhänge entfernt') && $m0['read_at'] === null, 'Liste neueste zuerst, Hinweis „Anhang entfernt“');
$mm = null; foreach ($l as $r) if ($r['subject'] === 'Bitte bestätigen') $mm = inbox_get($UA, (int)$r['id']);
t($mm && $mm['from_addr'] === 'social@example.org' && str_contains($mm['body_html_sanitized'], '<b>bestätige</b>') && str_contains($mm['body_html_sanitized'], '[Bild entfernt]') && !str_contains($mm['body_html_sanitized'], 'tracker.example') && (int)$mm['size'] === strlen($alt),
    'gespeichert: Absender, bereinigtes HTML ohne Tracking-Bild, Größe');
$c = inbox_counts($UA);
t($c['n'] === 3 && $c['unread'] === 3 && inbox_unread($UA) === 3 && inbox_unread($UB) === 0 && inbox_unread(0) === 0, 'Zähler: ungelesen je Konto');
$note = inbox_note($UA);
t($note && $note['href'] === 'postfach.php' && str_contains($note['title'], '3 neue Nachrichten') && inbox_note($UB) === null, 'Benachrichtigung (Mein Bereich): Eintrag nur mit Ungelesenem');

// ---------- Zugriff nur auf eigene Mails ----------
$id = (int)$mm['id'];
t(inbox_get($UB, $id) === null && !inbox_mark($UB, $id) && !inbox_delete($UB, $id) && inbox_get($UA, $id) !== null && inbox_get($UA, $id)['read_at'] === null, 'B kann A nicht lesen, markieren oder löschen');
inbox_empty($UB);
t(count(inbox_list($UA)) === 3 && inbox_list($UB) === [], 'B leert nur das eigene Postfach');
t(inbox_mark($UA, $id) && inbox_get($UA, $id)['read_at'] !== null && inbox_unread($UA) === 2 && inbox_mark($UA, $id, false) && inbox_get($UA, $id)['read_at'] === null, 'gelesen / ungelesen markieren');
t(inbox_mark_all($UA) === 3 && inbox_unread($UA) === 0, 'alle als gelesen');
t(inbox_delete($UA, $id) && inbox_get($UA, $id) === null && count(inbox_list($UA)) === 2 && !inbox_delete($UA, $id), 'löschen: weg aus Liste und Lesen, zweites Mal nichts');
$st = $db->prepare('SELECT body_text, subject FROM inbox_mail WHERE id = ?'); $st->execute([$id]); $gone = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
t($gone && $gone['body_text'] === '' && $gone['subject'] === '', 'löschen leert den Inhalt sofort');

// ---------- Obergrenzen + Aufbewahrung ----------
$ins = $db->prepare('INSERT INTO inbox_mail (user_id, subject, received, size) VALUES (?, ?, ?, ?)');
$db->beginTransaction();
for ($i = 0; $i < INBOX_CAP_COUNT + 5; $i++) $ins->execute([$UB, 'm' . $i, $now - 10000 + $i, 100]);
$db->commit();
$dropped = inbox_enforce_cap($UB);
$old = $db->prepare("SELECT COUNT(*) FROM inbox_mail WHERE user_id = ? AND subject IN ('m0','m4')"); $old->execute([$UB]); $oc = (int)$old->fetchColumn(); $old->closeCursor();
t($dropped === 5 && inbox_counts($UB)['n'] === INBOX_CAP_COUNT && $oc === 0, 'Obergrenze 500 Mails: die 5 ältesten fallen weg');
inbox_empty($UB);
$ins->execute([$UB, 'gross-alt', $now - 50, 30 * 1048576]); $ins->execute([$UB, 'gross-neu', $now - 10, 30 * 1048576]);
inbox_enforce_cap($UB);
$l = inbox_list($UB);
t(count($l) === 1 && $l[0]['subject'] === 'gross-neu', 'Obergrenze 50 MB: älteste Mail fällt weg');
$ins->execute([$UB, 'uralt', $now - (INBOX_RETENTION_DAYS + 1) * 86400, 10]);
inbox_delete($UB, (int)$l[0]['id'], $now - 2 * 86400);
$r = inbox_cleanup($now);
t(inbox_counts($UB)['n'] === 0 && (int)(function () use ($db, $UB) { $s = $db->prepare('SELECT COUNT(*) FROM inbox_mail WHERE user_id = ?'); $s->execute([$UB]); $c = $s->fetchColumn(); $s->closeCursor(); return $c; })() === 0 && count(inbox_list($UA)) === 2 && str_contains($r, '1 alte, 1 gelöschte'),
    'Aufräumen: älter als 90 Tage und gelöschte (> 1 Tag) endgültig weg, Frisches bleibt (' . $r . ')');
t(isset(TASKS['postfach']) && TASKS['postfach'][4] === true, 'Aufgabe „postfach“ im Aufgabenplaner (standardmäßig an)');

// ---------- Zustell-Skript als eigener Prozess (wie von Postfix aufgerufen) ----------
$pre = $tmp . '/prepend.php';
file_put_contents($pre, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); ' . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : ''));
$run = function (string $rcpt, string $mail, string $extra = '') use ($pre, $root): array {
    $p = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $pre, '-d', 'display_errors=stderr', $root . '/tools/inbox-deliver.php', $rcpt], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], $mail); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
    return [proc_close($p), $out];
};
$before = count(inbox_list($UA));
[$c1] = $run('u' . $UA . '@post.example.org', "From: Pipe <pipe@example.org>\nSubject: Ueber die Pipe\nMessage-ID: <pipe-1@x>\n\nHallo Pipe\n");
[$c2, $o2] = $run('u999999@post.example.org', "Subject: x\n\nx");
[$c3] = $run('--status', '');
t($c1 === 0 && count(inbox_list($UA)) === $before + 1 && in_array('Ueber die Pipe', array_column(inbox_list($UA), 'subject'), true), 'inbox-deliver.php: Mail von stdin gespeichert, Rückgabe 0');
t($c2 === 67 && str_contains($o2, '5.1.1'), 'inbox-deliver.php: unbekanntes Konto → 67 mit Text für die Unzustellbar-Meldung');
file_put_contents($pre, '<?php define("DATA_DIR", "/nonexistent/gn-inbox-test"); function inbox_parse() {}');
[$c4] = $run('u' . $UA . '@post.example.org', "Subject: x\n\nx");
t($c3 === 0 && $c4 === 75, 'inbox-deliver.php: Absturz → 75 (Postfix behält die Mail und versucht es später)');

// ---------- Schnellfilter: inbox_list($uid, …, $opt) ----------
$UC = auth_create('inc' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $rid, 'Carla');
$UD = auth_create('ind' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $rid, 'Dieter');
$dc = 'u' . $UC . '@post.example.org';
inbox_deliver("From: Shop <shop@example.org>\nSubject: Rabatt 100% heute\n\nNur heute: alles reduziert. " . str_repeat('lang ', 60), $dc, $now + 10);
inbox_deliver("From: Panel <panel@example.org>\nSubject: Server_neu gestartet\n\nDein Gameserver laeuft wieder.", $dc, $now + 11);
inbox_deliver("From: Anna Beispiel <anna@example.org>\nSubject: Hallo\n\nTreffen wir uns zum Kaffee?", $dc, $now + 12);
inbox_deliver($mixed, $dc, $now + 13);
inbox_deliver("From: Shop <shop@example.org>\nSubject: Rabatt 100% heute\n\nFremd", 'u' . $UD . '@post.example.org', $now + 14);
$lc = inbox_list($UC);
$sub = fn(array $l) => array_column($l, 'subject');
t(count($lc) === 4 && inbox_list($UC, 50, 0, 'inbox', []) === $lc, 'Filter: ohne Optionen wie bisher (rückwärtskompatibel)');
t(isset($lc[0]['preview']) && $sub(inbox_list($UC, 50, 0, 'inbox', ['q' => 'Rabatt'])) === ['Rabatt 100% heute'] && mb_strlen((string)inbox_list($UC, 50, 0, 'inbox', ['q' => 'Rabatt'])[0]['preview']) === 160
    && str_starts_with((string)inbox_list($UC, 50, 0, 'inbox', ['q' => 'Rabatt'])[0]['preview'], 'Nur heute'), 'Filter: Vorschau = erste 160 Zeichen des Texts');
t($sub(inbox_list($UC, 50, 0, 'inbox', ['q' => '100%'])) === ['Rabatt 100% heute'] && inbox_list($UC, 50, 0, 'inbox', ['q' => '%']) !== $lc && count(inbox_list($UC, 50, 0, 'inbox', ['q' => '%'])) === 1,
    'Filter: % wird als Zeichen gesucht, nicht als Platzhalter');
t($sub(inbox_list($UC, 50, 0, 'inbox', ['q' => '_'])) === ['Server_neu gestartet'] && inbox_list($UC, 50, 0, 'inbox', ['q' => 'Server_ne']) && !inbox_list($UC, 50, 0, 'inbox', ['q' => 'Serv_r']) && !inbox_list($UC, 50, 0, 'inbox', ['q' => '!']),
    'Filter: _ und ! werden maskiert');
t($sub(inbox_list($UC, 50, 0, 'inbox', ['q' => 'anna@example'])) === ['Hallo'] && $sub(inbox_list($UC, 50, 0, 'inbox', ['q' => 'beispiel'])) === ['Hallo'] && !inbox_list($UC, 50, 0, 'inbox', ['q' => 'Kaffee']),
    'Filter: Standard sucht Absender (Name/Adresse, ohne Groß/klein) und Betreff, nicht den Text');
t($sub(inbox_list($UC, 50, 0, 'inbox', ['q' => 'Kaffee', 'in' => ['body']])) === ['Hallo'] && !inbox_list($UC, 50, 0, 'inbox', ['q' => 'Hallo', 'in' => ['body']]) && count(inbox_list($UC, 50, 0, 'inbox', ['q' => 'u' . $UC . '@', 'in' => ['to']])) === 4
    && $sub(inbox_list($UC, 50, 0, 'inbox', ['q' => 'Hallo', 'in' => ['x; DROP TABLE inbox_mail']])) === ['Hallo'] && count(inbox_list($UC)) === 4, 'Filter: Suchbereiche Text/Empfänger, unbekannte Bereiche ignoriert');
$hallo = (int)inbox_list($UC, 50, 0, 'inbox', ['q' => 'Hallo'])[0]['id'];
inbox_mark($UC, $hallo, true); inbox_star($UC, $hallo, true);
t(count(inbox_list($UC, 50, 0, 'inbox', ['unread' => true])) === 3 && !in_array($hallo, array_map('intval', array_column(inbox_list($UC, 50, 0, 'inbox', ['unread' => true]), 'id')), true), 'Filter: nur ungelesene');
t(array_map('intval', array_column(inbox_list($UC, 50, 0, 'inbox', ['starred' => true]), 'id')) === [$hallo] && !inbox_list($UC, 50, 0, 'inbox', ['starred' => true, 'unread' => true]), 'Filter: nur markierte (Stern), kombinierbar');
t(count(inbox_list($UC, 50, 0, 'inbox', ['attach' => true])) === 1 && (int)inbox_list($UC, 50, 0, 'inbox', ['attach' => true])[0]['attachments'] === 2, 'Filter: nur mit Anhang');
t(inbox_list_count($UC, 'inbox', ['q' => 'Rabatt']) === 1 && inbox_list_count($UC) === 4 && inbox_list_count($UD, 'inbox', ['q' => 'Rabatt']) === 1 && inbox_list_count($UC, 'spam', ['q' => 'Rabatt']) === 0, 'Filter: Trefferzahl je Konto und Ordner');
$fremd = array_merge(inbox_list($UC, 200, 0, 'inbox', ['q' => 'Rabatt']), inbox_list($UC, 200, 0, 'inbox', ['q' => 'Fremd', 'in' => ['body', 'from', 'to', 'subject']]), inbox_list($UC, 200, 0, 'inbox', ['q' => 'u' . $UD, 'in' => ['to']]));
t(count($fremd) === 1 && !inbox_list($UD, 50, 0, 'inbox', ['q' => 'Kaffee', 'in' => ['body']]) && !inbox_list($UC, 50, 0, 'inbox', ['q' => 'Fremd', 'in' => ['body']]), 'Filter: Mails anderer Konten kommen nie zurück');

// ---------- postfach.php über HTTP (eingebauter PHP-Server, gleiche Datenbank) ----------
inbox_deliver("From: Bert-Dienst <b@example.org>\nSubject: Nur fuer Bert\n\nGeheim fuer Bert", 'u' . $UB . '@post.example.org');
$idB = (int)inbox_list($UB)[0]['id'];
$idA = 0; foreach (inbox_list($UA) as $r) if ($r['subject'] === 'Ueber die Pipe') $idA = (int)$r['id'];
inbox_mark($UA, $idA, false);
file_put_contents($tmp . '/cfg.json', json_encode(db_is_mysql() ? db_config() : null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if ($u !== "/postfach.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/postfach.php"; require "postfach.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, bool $csrf = true): array {
    global $port;
    $hdr = ['Origin: http://127.0.0.1:' . $port];
    if ($post !== null && $csrf) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
try {
    $r = req('/postfach.php');
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next=postfach.php'), 'HTTP: ohne Anmeldung → Anmeldung');
    $jar = $tmp . '/jarA'; req('/__testlogin/' . $UA, $jar);
    $r = req('/postfach.php', $jar);
    t($r['code'] === 200 && str_contains($r['body'], 'u' . $UA . '@post.example.org') && str_contains($r['body'], 'Ueber die Pipe') && !str_contains($r['body'], 'Nur fuer Bert')
        && preg_match('/class="pf-grid nx-masonry"/', $r['body']) && preg_match('/class="pf-side pf-card sz-s"/', $r['body']) && preg_match('/class="pf-listc pf-card sz-l"/', $r['body']), 'HTTP: Ordner (S) + Liste (L) im 4er-Raster mit eigener Adresse, nur eigene Mails');
    $r2 = req('/postfach.php?q=' . rawurlencode('Pipe') . '&nur=ungelesen', $jar);
    t($r2['code'] === 200 && str_contains($r2['body'], 'Ueber die Pipe') && str_contains($r2['body'], '<b>1</b> Treffer') && str_contains($r2['body'], 'Filter zurücksetzen') && !str_contains($r2['body'], 'Nur fuer Bert')
        && preg_match('/name="nur" value="" aria-pressed="true">● Ungelesen/', $r2['body']), 'HTTP: Schnellfilter (Suche + Ungelesen) mit Trefferzahl, nur eigene Mails');
    $r2 = req('/postfach.php?q=' . rawurlencode('Geheim fuer Bert') . '&in[]=body', $jar);
    t(str_contains($r2['body'], '<b>0</b> Treffer') && !str_contains($r2['body'], 'Geheim fuer Bert</span>'), 'HTTP: Textsuche findet keine fremden Mails');
    t(stripos($r['head'], "Content-Security-Policy: default-src 'self'") !== false && stripos($r['head'], "img-src 'self' data:") !== false && stripos($r['head'], 'Cache-Control: private, no-store') !== false, 'HTTP: eigene CSP (keine fremden Bilder), nicht zwischenspeichern');
    $r = req('/postfach.php?id=' . $idB, $jar);
    t($r['code'] === 200 && !str_contains($r['body'], 'Geheim fuer Bert') && str_contains($r['body'], 'gibt es nicht'), 'HTTP: fremde Mail (ID von B) nicht lesbar');
    $r = req('/postfach.php?id=' . $idA, $jar);
    t($r['code'] === 200 && str_contains($r['body'], 'Hallo Pipe') && preg_match('/pf-card sz-m" aria-labelledby/', $r['body']) && preg_match('/class="pf-listc pf-card sz-s"/', $r['body']) && inbox_get($UA, $idA)['read_at'] !== null, 'HTTP: Lesen öffnet die Mail im Raster (Ordner S | Liste S | Lesebereich M) und markiert sie gelesen');
    $r = req('/postfach.php', $jar, ['action' => 'delete', 'id' => $idB]);
    t($r['code'] === 302 && inbox_get($UB, $idB) !== null, 'HTTP: Löschen einer fremden Mail ändert nichts');
    $r = req('/postfach.php', $jar, ['action' => 'delete', 'id' => $idA], false);
    t($r['code'] === 403 && inbox_get($UA, $idA) !== null, 'HTTP: ohne CSRF-Token abgelehnt');
    $r = req('/postfach.php', $jar, ['action' => 'delete', 'id' => $idA]);
    t($r['code'] === 302 && inbox_get($UA, $idA)['trashed_at'] !== null && !in_array($idA, array_map('intval', array_column(inbox_list($UA), 'id')), true), 'HTTP: Löschen legt die eigene Mail in den Papierkorb');
    $r = req('/postfach.php', $jar, ['action' => 'delete', 'id' => $idA]);
    t($r['code'] === 302 && inbox_get($UA, $idA) === null, 'HTTP: im Papierkorb gelöscht = endgültig');
    $r = req('/postfach.php', $jar, ['action' => 'empty']);
    t(count(inbox_list($UA)) > 0, 'HTTP: Leeren nur mit Bestätigung');
    $r = req('/postfach.php', $jar, ['action' => 'empty', 'confirm' => '1']);
    t(inbox_list($UA) === [] && inbox_list($UB) !== [], 'HTTP: Leeren betrifft nur das eigene Postfach');
} finally { proc_terminate($proc); proc_close($proc); }
$log = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/PHP (Warning|Fatal|Notice|Deprecated)/', $log), 'HTTP: keine PHP-Warnungen' . (preg_match('/PHP (Warning|Fatal|Notice|Deprecated)[^\n]*/', $log, $m) ? ' – ' . $m[0] : ''));

// ---------- Seite, Widget, Zustell-Skript (statisch) ----------
$page = (string)file_get_contents($root . '/postfach.php');
t(str_contains($page, 'inbox_get($owner,') && str_contains($page, 'inbox_list($owner,') && str_contains($page, '$owner = $box !== \'\' ? team_box_id($box) : $uid;') && str_contains($page, 'guard_post()') && !preg_match('/\son[a-z]+="/i', $page) && !preg_match('/<script>/i', $page),
    'postfach.php: nur eigene Mails, POST nur mit guard_post, keine Inline-Skripte/-Handler');
t(str_contains($page, "img-src 'self' data:") && str_contains($page, "frame-src 'none'") && preg_match('/echo e\(\(string\)\$cur\[.body_text.\]/', $page) === 1, 'postfach.php: eigene CSP ohne fremde Bilder, Text immer maskiert');
t(isset(PAGE_DEFAULTS['postfach.php']) && PAGE_DEFAULTS['postfach.php'][4] === 'users', 'Seitenregister: postfach.php nur angemeldet');
$w = require $root . '/widgets/postfach/widget.php';
t(is_array($w) && $w['login'] === true && is_callable($w['render']) && is_callable($w['action']), 'Widget „📬 Postfach“: nur angemeldet');
$cli = (string)file_get_contents($root . '/tools/inbox-deliver.php');
t(str_starts_with($cli, "<?php\n") && str_contains($cli, "if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }") && str_contains($cli, 'INBOX_MAX_BYTES + 1'), 'inbox-deliver.php: nur Kommandozeile, liest höchstens 10 MB + 1 Byte');
$nav = (string)file_get_contents($root . '/inc/core/sitenav.php');
t(str_contains($nav, 'inbox_unread((int)$u[\'id\'])') && str_contains($nav, 'gn-mail'), 'Menü: Zähler ungelesener Mails');

echo "\n" . ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
