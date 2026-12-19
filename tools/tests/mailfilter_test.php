<?php
/**
 * Tests für die Mail-Filter im Postfach (inc/modules/inbox_filter.php, postfach.php?ordner=filter): Ordner, Papierkorb, Stern, Regeln
 * (Bedingungen, Reihenfolge, erster Treffer / weiter, Aktionen, Grenzen, kein Regex/ReDoS), Absender sperren/erlauben, Regel-Test gegen die
 * letzten 20 Mails, Abwesenheitsnotiz (eine je Absender in 7 Tagen, alle Unterdrückungs-Fälle, Header-Injection im Text).
 * Nur Testdaten (Wegwerf-Ordner, Test-Konten), kein Postfix, Versand nur über eine Attrappe.
 *   php tools/tests/mailfilter_test.php           (SQLite)
 *   php my.php tools/tests/mailfilter_test.php    (gleiche Tests gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmf-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('INBOX_SUPERUSERS_FILE', $tmp . '/superusers');
define('MAIL_SENDMAIL', '/nonexistent/sendmail');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/postfach.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/inbox.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$root = dirname(__DIR__, 2);
$now = time();
$err = function (callable $f) { try { $f(); return ''; } catch (InboxError $e) { return $e->getMessage(); } };

// ---------- Migration 7 ----------
t(!array_diff(['folder_id', 'starred', 'trashed_at', 'score'], db_columns($db, 'inbox_mail')) && !array_diff(['user_id', 'name'], db_columns($db, 'inbox_folder'))
    && !array_diff(['field', 'op', 'value', 'action', 'arg', 'stop', 'enabled', 'sort'], db_columns($db, 'inbox_rule')) && !array_diff(['pattern', 'kind'], db_columns($db, 'inbox_sender'))
    && !array_diff(['enabled', 'subject', 'body', 'date_from', 'date_to'], db_columns($db, 'inbox_vacation')) && !array_diff(['sender', 'sent_at'], db_columns($db, 'inbox_vacation_log'))
    && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 7, 'Migration 7: Ordner, Regeln, Absender-Listen, Abwesenheitsnotiz (' . $engine . ')');

$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MfS' . bin2hex(random_bytes(3))]); $rs = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rs, 'mail.send']);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MfN' . bin2hex(random_bytes(3))]); $rn = (int)$db->lastInsertId();
$sfx = bin2hex(random_bytes(2));
$UA = auth_create('mfa' . $sfx, 'Test-Passwort-123!', $rs, 'Anna');
$UB = auth_create('mfb' . $sfx, 'Test-Passwort-123!', $rn, 'Bert');
$db->prepare('UPDATE users SET created_at = ? WHERE id IN (?, ?)')->execute([date('Y-m-d H:i:s', $now - 30 * 86400), $UA, $UB]);
set_setting('inbox_domain', 'post.example.org'); set_setting('mail_domain', 'example.org');
$A = 'mfa' . $sfx . '@example.org';
$mail = fn(string $from, string $subj, string $extra = '', string $body = 'Hallo') => "From: $from\nSubject: $subj\nMessage-ID: <" . bin2hex(random_bytes(6)) . "@x>\n" . $extra . "\n" . $body;
$last = function (int $uid) use ($db) { $st = $db->prepare('SELECT * FROM inbox_mail WHERE user_id = ? ORDER BY id DESC LIMIT 1'); $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); return $r; };

// ---------- Ordner ----------
$F1 = inbox_folder_add($UA, 'Rechnungen', $now);
$F2 = inbox_folder_add($UA, '  Spiele  ', $now);
t($F1 > 0 && array_column(inbox_folders($UA), 'name') === ['Rechnungen', 'Spiele'] && inbox_folders($UB) === [], 'Ordner anlegen (Leerraum gekürzt), je Konto');
t(str_contains($err(fn() => inbox_folder_add($UA, 'rechnungen')), 'gibt es schon') && str_contains($err(fn() => inbox_folder_add($UA, 'Papierkorb')), 'fester Ordner') && str_contains($err(fn() => inbox_folder_add($UA, str_repeat('x', 41))), '1–40'), 'doppelte/feste/zu lange Namen abgelehnt');
t(!inbox_folder_rename($UB, $F1, 'Weg') && !inbox_folder_delete($UB, $F1) && inbox_folder_rename($UA, $F2, 'Games'), 'fremde Ordner: nicht umbenennen/löschen');
$c0 = count(inbox_folders($UA)); for ($i = $c0; $i < INBOX_MAX_FOLDERS; $i++) inbox_folder_add($UA, 'Z' . $i, $now);
t(str_contains($err(fn() => inbox_folder_add($UA, 'Zuviel')), 'Höchstens 30'), 'höchstens 30 Ordner');
foreach (inbox_folders($UA) as $f) if (strpos($f['name'], 'Z') === 0) inbox_folder_delete($UA, (int)$f['id']);

// ---------- Absender-Listen ----------
t(inbox_sender_pattern('Boss@Firma.DE') === 'boss@firma.de' && inbox_sender_pattern('@spam.example') === 'spam.example' && inbox_sender_pattern("x@y.de\r\nBcc: z") === '' && inbox_sender_pattern('a b@c.de') === '' && inbox_sender_pattern('*.de') === '',
    'Muster: Adresse oder Domain, sonst nichts (keine Platzhalter, keine Zeilenumbrüche)');
t(inbox_sender_match('x@mail.spam.example', ['spam.example']) && inbox_sender_match('x@spam.example', ['spam.example']) && !inbox_sender_match('x@notspam.example', ['spam.example']) && inbox_sender_match('boss@firma.de', ['boss@firma.de']) && !inbox_sender_match('boss2@firma.de', ['boss@firma.de']),
    'Domain passt genau oder als Unterdomain – nie als Teilwort');
inbox_sender_add($UA, 'block', 'spam.example', $now); inbox_sender_add($UA, 'allow', 'freund.example', $now);
inbox_sender_add($UA, 'allow', 'spam.example', $now);
t(array_column(inbox_senders($UA, 'block'), 'pattern') === [] && array_column(inbox_senders($UA, 'allow'), 'pattern') === ['freund.example', 'spam.example'], 'eine Domain ist nie gleichzeitig gesperrt und erlaubt');
inbox_sender_add($UA, 'block', 'spam.example', $now);
inbox_deliver($mail('x@sub.spam.example', 'Gesperrt'), $A, $now);
$r = $last($UA);
t($r['trashed_at'] !== null && $r['body_text'] !== '' && $r['deleted_at'] === null && count(inbox_list($UA, 50, 0, 'trash')) === 1, 'gesperrter Absender → Papierkorb (nicht endgültig gelöscht)');
inbox_deliver($mail('Freund <f@freund.example>', 'Erlaubt', "X-Spam-Status: Yes, score=8.0\n"), $A, $now);
$r = $last($UA);
t((int)$r['spam'] === 0 && (int)$r['score'] === 80, 'erlaubter Absender: trotz Spam-Markierung im Posteingang (Punkte gespeichert)');
inbox_sender_add($UB, 'block', 'b.example', $now); $bid = (int)inbox_senders($UB, 'block')[0]['id'];
t(!inbox_sender_del($UA, $bid) && inbox_sender_del($UB, $bid), 'Listen-Einträge nur für das eigene Konto');

// ---------- Regeln: Prüfen + Grenzen ----------
t(str_contains($err(fn() => inbox_rule_save($UA, ['field' => 'x', 'op' => 'contains', 'value' => 'a', 'action' => 'read'])), 'Feld') && str_contains($err(fn() => inbox_rule_save($UA, ['field' => 'from', 'op' => 'regex', 'value' => 'a', 'action' => 'read'])), 'Vergleich')
    && str_contains($err(fn() => inbox_rule_save($UA, ['field' => 'from', 'op' => 'contains', 'value' => 'a', 'action' => 'forward'])), 'Aktion') && str_contains($err(fn() => inbox_rule_save($UA, ['field' => 'from', 'op' => 'contains', 'value' => str_repeat('a', 201), 'action' => 'read'])), '1–200')
    && str_contains($err(fn() => inbox_rule_save($UA, ['field' => 'score', 'value' => 'viel', 'action' => 'read'])), 'Zahl') && str_contains($err(fn() => inbox_rule_save($UA, ['field' => 'from', 'op' => 'contains', 'value' => 'a', 'action' => 'move', 'arg' => 999999])), 'eigenen Ordner'),
    'Regeln: unbekannte Felder/Vergleiche (kein Regex)/Aktionen (kein Weiterleiten), zu langer Text, keine Zahl, fremder Ordner → abgelehnt');
$FB = inbox_folder_add($UB, 'Bert-Ordner', $now);
t(str_contains($err(fn() => inbox_rule_save($UA, ['field' => 'from', 'op' => 'contains', 'value' => 'a', 'action' => 'move', 'arg' => $FB])), 'eigenen Ordner'), 'verschieben nur in eigene Ordner');
t(inbox_rule_clean($UA, ['field' => 'score', 'value' => '4,5', 'action' => 'read'])['value'] === '4.5' && inbox_rule_clean($UA, ['field' => 'subject', 'op' => 'contains', 'value' => "a\r\nb", 'action' => 'read'])['value'] === 'a b', 'Punkte mit Komma, Steuerzeichen im Suchtext entfernt');
for ($i = 0; $i < INBOX_MAX_RULES; $i++) inbox_rule_save($UB, ['field' => 'subject', 'op' => 'contains', 'value' => 'r' . $i, 'action' => 'read']);
t(str_contains($err(fn() => inbox_rule_save($UB, ['field' => 'subject', 'op' => 'contains', 'value' => 'zu viel', 'action' => 'read'])), 'Höchstens 50') && count(inbox_rules($UB)) === 50, 'höchstens 50 Regeln');
$rb = (int)inbox_rules($UB)[0]['id'];
t(!inbox_rule_delete($UA, $rb) && str_contains($err(fn() => inbox_rule_save($UA, ['field' => 'from', 'op' => 'contains', 'value' => 'x', 'action' => 'read'], $rb)), 'nicht gefunden') && inbox_rules($UB)[0]['value'] === 'r0', 'fremde Regeln: nicht löschen, nicht ändern');

// ---------- Regeln: Vergleiche ----------
$m = ['from_addr' => 'rechnung@shop.example', 'from_name' => 'Shop GmbH', 'to' => $A . ', Team <team@example.org>', 'subject' => 'Ihre Rechnung Nr. 5', 'text' => "Betrag: 10 €\nDanke", 'score' => 3.2, 'attachments' => 1];
$R = fn($f, $o, $v) => ['field' => $f, 'op' => $o, 'value' => $v];
t(inbox_rule_match($R('from', 'contains', 'SHOP'), $m) && inbox_rule_match($R('from', 'equals', 'rechnung@shop.example'), $m) && inbox_rule_match($R('from', 'ends', '@shop.example'), $m) && !inbox_rule_match($R('from', 'equals', 'shop'), $m), 'Von: enthält (auch Name), ist gleich, endet auf');
t(inbox_rule_match($R('to', 'equals', 'team@example.org'), $m) && inbox_rule_match($R('to', 'ends', '@example.org'), $m) && inbox_rule_match($R('subject', 'contains', 'rechnung'), $m) && inbox_rule_match($R('body', 'contains', 'betrag: 10'), $m) && !inbox_rule_match($R('subject', 'ends', 'rechnung'), $m), 'An (jede Adresse), Betreff, Text – ohne Groß/klein');
t(inbox_rule_match(['field' => 'score', 'op' => 'gt', 'value' => '3'], $m) && !inbox_rule_match(['field' => 'score', 'op' => 'gt', 'value' => '3.2'], $m) && inbox_rule_match(['field' => 'attachment', 'op' => 'yes', 'value' => ''], $m) && !inbox_rule_match(['field' => 'attachment', 'op' => 'yes', 'value' => ''], ['attachments' => 0] + $m), 'Spam-Punkte über X, Anhang entfernt');
t(!inbox_rule_match($R('subject', 'contains', 'R.*g'), $m) && inbox_rule_match($R('subject', 'contains', 'R.*g'), ['subject' => 'Text R.*g wörtlich'] + $m), 'Sonderzeichen gelten wörtlich (keine regulären Ausdrücke)');
$t0 = microtime(true); inbox_rule_match($R('body', 'contains', str_repeat('a', 199) . 'b'), ['text' => str_repeat('a', 500000)] + $m);
t(microtime(true) - $t0 < 1.0, 'großer Text mit „bösem“ Suchmuster: schnell (kein ReDoS)');

// ---------- Regeln bei der Zustellung: Reihenfolge, Aktionen ----------
$r1 = inbox_rule_save($UA, ['field' => 'subject', 'op' => 'contains', 'value' => 'rechnung', 'action' => 'move', 'arg' => $F1]);
$r2 = inbox_rule_save($UA, ['field' => 'subject', 'op' => 'contains', 'value' => 'rechnung', 'action' => 'star']);
inbox_deliver($mail('shop@x.example', 'Rechnung 1'), $A, $now);
$r = $last($UA);
t((int)$r['folder_id'] === $F1 && (int)$r['starred'] === 0 && count(inbox_list($UA, 50, 0, 'f' . $F1)) === 1, 'erster Treffer verschiebt in den Ordner, danach Schluss (Regel 2 nicht angewendet)');
inbox_rule_save($UA, ['field' => 'subject', 'op' => 'contains', 'value' => 'rechnung', 'action' => 'move', 'arg' => $F1, 'continue' => 1], $r1);
inbox_deliver($mail('shop@x.example', 'Rechnung 2'), $A, $now);
$r = $last($UA);
t((int)$r['folder_id'] === $F1 && (int)$r['starred'] === 1, '„weiter prüfen“: beide Regeln wirken');
inbox_rule_move($UA, $r2, -1);
inbox_rule_save($UA, ['field' => 'subject', 'op' => 'contains', 'value' => 'rechnung', 'action' => 'star'], $r2);
inbox_deliver($mail('shop@x.example', 'Rechnung 3'), $A, $now);
$r = $last($UA);
t(array_map(fn($x) => (int)$x['id'], inbox_rules($UA)) === [$r2, $r1] && (int)$r['starred'] === 1 && $r['folder_id'] === null, 'Reihenfolge geändert: Stern-Regel zuerst, beendet → nicht verschoben');
t(!inbox_rule_move($UA, $r2, -1) && !inbox_rule_move($UB, $r1, 1), 'oberste Regel nicht weiter nach oben, fremde gar nicht');
inbox_rule_save($UA, ['field' => 'subject', 'op' => 'contains', 'value' => 'rechnung', 'action' => 'star', 'enabled' => 0], $r2);
inbox_deliver($mail('shop@x.example', 'Rechnung 4'), $A, $now);
t((int)$last($UA)['folder_id'] === $F1, 'ausgeschaltete Regel wird übersprungen');
inbox_rule_delete($UA, $r1); inbox_rule_delete($UA, $r2);
inbox_rule_save($UA, ['field' => 'from', 'op' => 'ends', 'value' => '@news.example', 'action' => 'read']);
inbox_rule_save($UA, ['field' => 'score', 'value' => '5', 'action' => 'trash']);
inbox_rule_save($UA, ['field' => 'from', 'op' => 'equals', 'value' => 'nerv@laut.example', 'action' => 'block']);
$u0 = inbox_counts($UA)['unread'];
inbox_deliver($mail('Newsletter <info@news.example>', 'Woche'), $A, $now);
t($last($UA)['read_at'] !== null && inbox_counts($UA)['unread'] === $u0, 'als gelesen markieren: zählt nicht als ungelesen');
inbox_deliver($mail('a@b.example', 'Grenzfall', "X-Spam-Status: No, score=5.5\n"), $A, $now);
t($last($UA)['trashed_at'] !== null && (int)$last($UA)['spam'] === 0, 'Spam-Punkte über 5 → Papierkorb');
inbox_deliver($mail('nerv@laut.example', 'Eins'), $A, $now); inbox_deliver($mail('Nerv@Laut.example', 'Zwei'), $A, $now);
t(in_array('nerv@laut.example', array_column(inbox_senders($UA, 'block'), 'pattern'), true) && $last($UA)['trashed_at'] !== null, 'Absender sperren: in die Sperrliste, weitere Mails in den Papierkorb');
$hits = (int)$db->query("SELECT SUM(hits) FROM inbox_rule WHERE user_id = $UA")->fetchColumn();
t($hits >= 3, 'Treffer werden gezählt');

// ---------- Regel testen (letzte 20 Mails) ----------
for ($i = 0; $i < 25; $i++) inbox_deliver($mail('bulk@masse.example', 'Masse ' . $i), $A, $now + $i);
$hitsT = inbox_rule_test($UA, ['field' => 'from', 'op' => 'ends', 'value' => 'masse.example']);
$hitsS = inbox_rule_test($UA, ['field' => 'subject', 'op' => 'contains', 'value' => 'rechnung']);
t(count($hitsT) === 20 && $hitsS === [] && count(inbox_list($UA, 200)) > 0, 'Test: nur die letzten 20 Mails, ändert nichts');

// ---------- Papierkorb, Stern, Verschieben ----------
$id = (int)inbox_list($UA)[0]['id'];
t(inbox_trash($UA, $id, $now) && !inbox_trash($UA, $id, $now) && in_array($id, array_map('intval', array_column(inbox_list($UA, 200, 0, 'trash'), 'id')), true) && inbox_move($UA, $id, 0) && in_array($id, array_map('intval', array_column(inbox_list($UA, 200), 'id')), true), 'Papierkorb und zurück');
t(!inbox_trash($UB, $id) && !inbox_star($UB, $id, true) && !inbox_move($UB, $id, 0) && !inbox_move($UA, $id, $FB) && inbox_star($UA, $id, true) && (int)inbox_get($UA, $id)['starred'] === 1, 'Stern/Verschieben nur eigene Mails und eigene Ordner');
$tc = inbox_counts($UA)['trash'];
t($tc >= 3 && inbox_trash_empty($UA, $now) === $tc && inbox_counts($UA)['trash'] === 0, 'Papierkorb leeren (endgültig)');
inbox_trash($UA, $id, $now - 31 * 86400);
inbox_cleanup($now);
t(inbox_get($UA, $id) === null, 'Papierkorb wird nach 30 Tagen geleert');
inbox_deliver($mail('x@y.example', 'In Ordner'), $A, $now); $mv = (int)$last($UA)['id']; inbox_move($UA, $mv, $F2);
inbox_folder_delete($UA, $F2);
t(inbox_get($UA, $mv)['folder_id'] === null, 'Ordner löschen: Mails zurück in den Posteingang');

// ---------- Abwesenheitsnotiz ----------
$db->exec("DELETE FROM inbox_rule WHERE user_id = $UA");
$sent = [];
$tr = function (string $from, array $rcpts, string $raw) use (&$sent) { $sent[] = [$from, $rcpts, $raw]; return [true, 'ok']; };
inbox_deliver($mail('kunde@k.example', 'Frage'), $A, $now, $tr);
t($sent === [], 'aus: keine Antwort');
t(str_contains($err(fn() => inbox_vacation_save($UA, true, 'x', '', '', '')), 'Text') && str_contains($err(fn() => inbox_vacation_save($UA, true, 'x', 'y', '2026-13-01', '')), 'JJJJ') && str_contains($err(fn() => inbox_vacation_save($UA, true, 'x', 'y', '2026-12-10', '2026-12-01')), 'vor dem Anfang'), 'Prüfung: Text nötig, gültige Daten, Ende nach Anfang');
inbox_vacation_save($UA, true, "Urlaub\r\nBcc: opfer@x.example", "Bin weg.\nBcc: opfer2@x.example\n\nX-Evil: 1", date('Y-m-d', $now - 86400), date('Y-m-d', $now + 86400), $now);
inbox_deliver($mail('Kunde <kunde@k.example>', 'Frage 2'), $A, $now, $tr);
[$hd, $bd] = explode("\n\n", $sent[0][2] ?? "\n\n", 2);
t(count($sent) === 1 && $sent[0][0] === $A && $sent[0][1] === ['kunde@k.example'] && str_contains($hd, 'Auto-Submitted: auto-replied') && str_contains($hd, 'In-Reply-To: <'), 'aktiv: Antwort vom eigenen Absender mit Auto-Submitted und In-Reply-To');
t(!preg_match('/^(Bcc|X-Evil):/mi', $hd) && preg_match_all('/^Subject:/mi', $hd) === 1 && str_contains(quoted_printable_decode($bd), 'Bcc: opfer2@x.example'), 'Header-Injection im Betreff/Text der Notiz wirkungslos (Text bleibt im Inhalt)');
inbox_deliver($mail('kunde@k.example', 'Frage 3'), $A, $now + 3600, $tr);
inbox_deliver($mail('kunde@k.example', 'Frage 4'), $A, $now + 8 * 86400, $tr);
t(count($sent) === 1, 'höchstens eine Antwort je Absender in 7 Tagen (Zeitraum vorbei → auch keine)');
inbox_vacation_save($UA, true, '', 'Bin weg.', '', '', $now);
inbox_deliver($mail('kunde@k.example', 'Frage 5'), $A, $now + 8 * 86400, $tr);
t(count($sent) === 2 && str_contains($sent[1][2], 'Subject: Automatische Antwort: Frage 5'), 'nach 7 Tagen wieder eine Antwort; ohne Betreff „Automatische Antwort: …“');
$cases = [
    'Spam' => [$mail('s1@q.example', 'x', "X-Spam: yes\n"), 's1'],
    'Liste' => [$mail('s2@q.example', 'x', "List-Id: <liste.q.example>\n"), 's2'],
    'Precedence bulk' => [$mail('s3@q.example', 'x', "Precedence: bulk\n"), 's3'],
    'Auto-Submitted' => [$mail('s4@q.example', 'x', "Auto-Submitted: auto-generated\n"), 's4'],
    'noreply' => [$mail('noreply@q.example', 'x'), 'n'],
    'no-reply+tag' => [$mail('no-reply+abc@q.example', 'x'), 'n'],
    'mailer-daemon' => [$mail('MAILER-DAEMON@q.example', 'x'), 'n'],
    'postmaster' => [$mail('postmaster@q.example', 'x'), 'n'],
    '-request' => [$mail('liste-request@q.example', 'x'), 'n'],
    'eigene Adresse' => [$mail($A, 'x'), 'n'],
    'eigene u<ID>' => [$mail('u' . $UA . '@post.example.org', 'x'), 'n'],
    'Bounce' => ["From: Mail <x@q.example>\nSubject: x\nContent-Type: multipart/report; report-type=delivery-status; boundary=b\n\n--b\n\nx\n--b--\n", 'n'],
    'ohne Absender' => ["Subject: x\n\nx", 'n'],
];
$bad = [];
foreach ($cases as $name => [$raw]) { $before = count($sent); inbox_deliver($raw, $A, $now + 9 * 86400, $tr); if (count($sent) !== $before) $bad[] = $name; }
t($bad === [], 'nie Antwort an Spam, Listen, Massenmails, automatische Mails, noreply/System, eigene Adressen, Bounces' . ($bad ? ' – trotzdem: ' . implode(', ', $bad) : ''));
inbox_sender_add($UA, 'block', 'gesperrt.example', $now);
$before = count($sent); inbox_deliver($mail('x@gesperrt.example', 'x'), $A, $now + 9 * 86400, $tr);
t(count($sent) === $before, 'gesperrter Absender (Papierkorb): keine Antwort');
inbox_vacation_save($UA, true, '', 'Bin weg.', date('Y-m-d', $now + 30 * 86400), '', $now);
$before = count($sent); inbox_deliver($mail('neu1@z.example', 'x'), $A, $now, $tr);
t(count($sent) === $before, 'vor dem Zeitraum: keine Antwort');
inbox_vacation_save($UA, true, '', 'Bin weg.', '', '', $now);
set_setting('mail_domain', '');
$before = count($sent); inbox_deliver($mail('neu2@z.example', 'x'), 'u' . $UA . '@post.example.org', $now, $tr);
set_setting('mail_domain', 'example.org');
t(count($sent) === $before, 'Mailserver aus: keine Antwort');
inbox_vacation_save($UB, true, '', 'Bin weg.', '', '', $now);
$before = count($sent); inbox_deliver($mail('neu3@z.example', 'x'), 'mfb' . $sfx . '@example.org', $now, $tr);
t(count($sent) === $before, 'ohne Recht mail.send: keine Antwort');
for ($i = 0; $i < INBOX_VAC_DAILY + 3; $i++) inbox_deliver($mail('viele' . $i . '@v.example', 'x'), $A, $now + 20 * 86400, $tr);
$st = $db->prepare('SELECT COUNT(*) FROM inbox_vacation_log WHERE user_id = ? AND sent_at = ?'); $st->execute([$UA, $now + 20 * 86400]);
$vc = (int)$st->fetchColumn(); $st->closeCursor();
t($vc === INBOX_VAC_DAILY, 'höchstens 50 Abwesenheitsantworten am Tag');

// ---------- postfach.php?ordner=filter über HTTP ----------
inbox_deliver($mail('Test <t@fremd.example>', 'Testmail fuer Regel'), $A, $now + 21 * 86400);
file_put_contents($tmp . '/cfg.json', json_encode(db_is_mysql() ? db_config() : null));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("INBOX_SUPERUSERS_FILE", ' . var_export(INBOX_SUPERUSERS_FILE, true) . '); define("MAIL_SENDMAIL", "/nonexistent/sendmail");'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if ($u === "/inc/modules/inbox_filter_view.php") { require "inc/modules/inbox_filter_view.php"; exit; }'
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
try {
    $jar = $tmp . '/jar'; req('/__testlogin/' . $UA, $jar);
    $r = req('/postfach.php?ordner=filter', $jar);
    t($r['code'] === 200 && str_contains($r['body'], 'aria-current="page">⚙ Filter') && str_contains($r['body'], 'value="rule_save"') && str_contains($r['body'], 'value="folder_add"') && str_contains($r['body'], 'value="sender_add"') && str_contains($r['body'], 'value="vacation_save"')
        && preg_match_all('/class="pf-card sz-m"/', $r['body']) === 4 && !preg_match('/\son[a-z]+="/i', $r['body']), 'HTTP: ⚙ Filter mit Regeln, Formular, Ordnern, Listen (je M) und Abwesenheitsnotiz, ohne Inline-Handler');
    $r = req('/postfach.php', $jar, ['action' => 'rule_save', 'rule_action' => 'star', 'field' => 'subject', 'op' => 'contains', 'value' => 'testmail', 'arg' => 0, 'enabled' => 1, 'id' => 0]);
    $mine = inbox_rules($UA);
    $rid = (int)end($mine)['id'];
    t(end($mine)['value'] === 'testmail' && (int)end($mine)['enabled'] === 1, 'HTTP: Regel gespeichert');
    $r = req('/postfach.php?ordner=filter&test=' . $rid, $jar);
    t(str_contains($r['body'], 'Testmail fuer Regel') && str_contains($r['body'], 'würden passen'), 'HTTP: Regel testen zeigt Treffer aus den letzten 20 Mails');
    $r = req('/postfach.php', $jar, ['action' => 'rule_save', 'rule_action' => 'star', 'id' => $rid, 'field' => 'subject', 'op' => 'contains', 'value' => 'testmail', 'arg' => 0]);
    t((int)inbox_rules($UA)[count(inbox_rules($UA)) - 1]['enabled'] === 0, 'HTTP: Haken „eingeschaltet“ weg → Regel aus');
    $jarB = $tmp . '/jarB'; req('/__testlogin/' . $UB, $jarB);
    req('/postfach.php', $jarB, ['action' => 'rule_delete', 'id' => $rid]);
    req('/postfach.php', $jarB, ['action' => 'folder_delete', 'id' => $F1]);
    $r = req('/postfach.php?ordner=filter&test=' . $rid, $jarB);
    t(count(inbox_rules($UA)) === count($mine) && inbox_folder_owned($UA, $F1) && !str_contains($r['body'], 'Testmail fuer Regel'), 'HTTP: fremde Regel/fremder Ordner bleiben, fremde Regel nicht testbar');
    $r = req('/postfach.php', $jar, ['action' => 'vacation_save', 'enabled' => 1, 'subject' => 'Weg', 'body' => 'Bis bald', 'date_from' => '', 'date_to' => '']);
    t((int)inbox_vacation($UA)['enabled'] === 1 && inbox_vacation($UA)['body'] === 'Bis bald', 'HTTP: Abwesenheitsnotiz gespeichert');
    $r = req('/postfach.php?ordner=f' . $F1, $jar);
    t(str_contains($r['body'], 'Rechnung') && str_contains($r['body'], 'aria-current="page" data-no-i18n>📁 Rechnungen'), 'HTTP: eigener Ordner als Reiter mit seinen Mails');
    $r = req('/inc/modules/inbox_filter_view.php', '');
    t($r['code'] === 404, 'Filter-Ansicht nicht direkt aufrufbar');
} finally { proc_terminate($proc); proc_close($proc); }
$log = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/PHP (Warning|Fatal|Notice|Deprecated)/', $log), 'HTTP: keine PHP-Warnungen' . (preg_match('/PHP (Warning|Fatal|Notice|Deprecated)[^\n]*/', $log, $mm) ? ' – ' . $mm[0] : ''));
$src = (string)file_get_contents($root . '/inc/modules/inbox_filter.php');
t(!preg_match('/preg_match\(\s*\$/', $src) && !str_contains($src, "'forward'"), 'Filter-Code: nie ein Muster aus Benutzereingaben, kein Weiterleiten');

echo "\n" . ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
