<?php
/**
 * Tests für 9.3 Community: Kollab-Suche (collab.php), Creator-Newsletter (newsletter.php, Admin → Newsletter), Moderations-Dashboard
 * der Clubs (clubs3.php) und frei angeordnete Profil-Karten (u.php / me.php) – nur Testdaten, Mail über einen Mock.
 *   php tools/tests/collab93_test.php              (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/collab93_test.php       (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnc93-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/me.php';
require $root . '/inc/modules/collab.php';
require $root . '/inc/modules/newsletter.php';
require $root . '/inc/modules/nexusacct.php';
require $root . '/inc/modules/clubs.php';
require $root . '/inc/core/tasks.php';
require_once $root . '/inc/core/accounts.php';
acc_schema();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function rl_reset(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
me_schema(); cb_schema(); news_schema();
if (db_is_mysql()) foreach (['collab_posts', 'collab_requests', 'collab_reports', 'news_subs', 'news_issues', 'news_queue', 'news_log'] as $tb) $db->exec('DELETE FROM ' . $tb);   // Test-MySQL bleibt zwischen Läufen bestehen
set_setting('community_wordfilter', ''); set_setting('news_guests', '1'); set_setting('news_from', ''); set_setting('news_hour', ''); set_setting('news_batch', '50'); set_setting('news_per_hour', '300');
$tag = bin2hex(random_bytes(3));
$mkrole = function (array $perms) use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['C93' . $tag . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rPlain = $mkrole([]); $rMod = $mkrole(['admin.access', 'collab.moderate']); $rNews = $mkrole(['admin.access', 'newsletter.manage']);
$U = [];
foreach (['ann' => $rPlain, 'ben' => $rPlain, 'cat' => $rPlain, 'dan' => $rPlain, 'eve' => $rPlain, 'mod' => $rMod, 'news' => $rNews] as $k => $r) $U[$k] = auth_create($k . $tag, 'Test-Passwort-123!', $r, ucfirst($k) . ' Test');
$db->prepare("UPDATE users SET email = ? WHERE id = ?")->execute(['news-' . $tag . '@example.org', $U['news']]);
$db->prepare("UPDATE users SET email = ? WHERE id = ?")->execute(['ann-' . $tag . '@example.org', $U['ann']]);

// ---------- Rechte, Seiten, Aufgaben ----------
t(isset(PERMISSIONS['collab.moderate'], PERMISSIONS['newsletter.manage']), 'neue Rechte collab.moderate + newsletter.manage (' . $engine . ')');
t(isset(PAGE_DEFAULTS['collab.php'], PAGE_DEFAULTS['newsletter.php']) && PAGE_DEFAULTS['collab.php'][4] === 'public', 'Seitenregister: collab.php, newsletter.php');
t(isset(TASKS['newsletter'], TASKS['collab']), 'Aufgaben „newsletter“ und „collab“');
t(in_array('collab_posts', db_tables($db), true) && in_array('news_subs', db_tables($db), true) && in_array('news_queue', db_tables($db), true), 'Tabellen angelegt');
$src = '';
foreach (['collab.php', 'newsletter.php', 'inc/modules/collab.php', 'inc/modules/newsletter.php', 'inc/modules/clubs3.php', 'inc/admin/community_tab.php'] as $f) $src .= file_get_contents($root . '/' . $f);
preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $src, $m);
t(!array_diff($m[0], []), 'keine fest eingetragene E-Mail-Adresse im Code ' . json_encode($m[0]));

// ---------- Kollab-Suche ----------
rl_reset();
$good = ['title' => 'Rigger für Fuchs-Avatar', 'roles' => ['rigger', 'tester', 'quatsch'], 'descr' => "Ich habe ein fertiges Modell und brauche Hilfe beim Rigging.\nPhysBones!", 'timeframe' => 'month', 'comp' => 'paid', 'contact' => 'ann#1234'];
t(throws(fn() => cb_create($U['ann'], array_merge($good, ['title' => 'kurz'])), '/Titel/'), 'Titel zu kurz abgelehnt');
t(throws(fn() => cb_create($U['ann'], array_merge($good, ['roles' => ['nix']])), '/Rolle/'), 'ohne gültige Rolle abgelehnt');
t(throws(fn() => cb_create($U['ann'], array_merge($good, ['descr' => 'zu kurz'])), '/Beschreibung/'), 'Beschreibung zu kurz abgelehnt');
t(throws(fn() => cb_create(0, $good), '/anmelden/'), 'ohne Konto kein Gesuch');
$p1 = cb_create($U['ann'], $good);
$r1 = cb_row($p1);
t($r1 && $r1['roles'] === 'rigger,tester' && $r1['status'] === 'open' && (int)$r1['expires'] - (int)$r1['created'] === 60 * 86400, 'Gesuch angelegt: nur bekannte Rollen, offen, Ablauf 60 Tage');
$pub = cb_view($p1, 0);
t($pub && !isset($pub['contact']) && !isset($pub['requests']) && $pub['author'] === 'Ann Test', 'Gast sieht das Gesuch ohne Kontakt und ohne Anfragen');
$p2 = cb_create($U['ann'], array_merge($good, ['title' => 'Musik für Club-Welt', 'roles' => ['musician'], 'comp' => 'free']));
$p3 = cb_create($U['ann'], array_merge($good, ['title' => 'Welt 100% fertig_machen', 'roles' => ['world', 'scripter']]));
rl_reset();
t(throws(fn() => cb_create($U['ann'], array_merge($good, ['title' => 'Viertes Gesuch heute'])), '/24 Stunden/'), 'höchstens 3 neue Gesuche je 24 Std.');
$ids = fn(array $l) => array_column($l, 'id');
t($ids(cb_list(['role' => 'musician'])) === [$p2], 'Filter Rolle (musician)');
t($ids(cb_list(['role' => 'rigger'])) === [$p1], 'Filter Rolle (erste in der Liste)');
t($ids(cb_list(['role' => 'scripter'])) === [$p3], 'Filter Rolle (letzte in der Liste)');
t($ids(cb_list(['comp' => 'free'])) === [$p2], 'Filter Vergütung');
t($ids(cb_list(['q' => '100%'])) === [$p3] && $ids(cb_list(['q' => 'fertig_m'])) === [$p3] && cb_list(['q' => 'x%y']) === [] && cb_list(['q' => 'Welt_100']) === [] , 'Suche: % und _ werden wörtlich gesucht');
t(throws(fn() => cb_list(['role' => "x' OR 1=1 --"])) === false, 'unbekannte Rolle im Filter wird ignoriert');
set_setting('community_wordfilter', 'spamwort');
$pF = cb_create($U['ben'], array_merge($good, ['title' => 'Kauft hier s.p.a.m.w.o.r.t', 'roles' => ['artist']]));
t(cb_row($pF)['status'] === 'review' && cb_view($pF, 0) === null && cb_view($pF, $U['ben']) !== null && !in_array($pF, $ids(cb_list([])), true), 'Wortfilter: Gesuch wartet auf Prüfung, nur für die Person sichtbar');
set_setting('community_wordfilter', '');
// Kontaktanfragen
rl_reset();
t(throws(fn() => cb_request($U['ann'], $p1, 'Ich mache das selbst gern', 'ann'), '/eigenes/'), 'keine Anfrage an das eigene Gesuch');
t(throws(fn() => cb_request($U['ben'], $p1, 'kurz', 'ben#1'), '/Nachricht/'), 'Nachricht zu kurz');
t(throws(fn() => cb_request($U['ben'], $p1, 'Ich kann riggen, schau mal', ''), '/erreicht/'), 'Kontakt ist Pflicht');
cb_request($U['ben'], $p1, 'Ich kann riggen, <b>schau</b> mal', 'ben#5678');
t(throws(fn() => cb_request($U['ben'], $p1, 'Nochmal ich, bitte melden', 'ben#5678'), '/schon angefragt/'), 'nur eine Anfrage je Person und Gesuch');
$v = cb_view($p1, $U['ben']);
t($v['my_request']['status'] === 'pending' && $v['my_request']['contact'] === '', 'Anfragende:r sieht den Kontakt erst nach dem Annehmen');
$vo = cb_view($p1, $U['ann']);
t(count($vo['requests']) === 1 && $vo['requests'][0]['contact'] === '' && $vo['requests'][0]['name'] === 'Ben Test' && $vo['contact'] === 'ann#1234', 'Eigentümer:in sieht Anfrage ohne Kontakt (vor dem Annehmen)');
t(throws(fn() => cb_request_answer($U['cat'], $vo['requests'][0]['id'], true), '/nicht gefunden/'), 'fremde Person kann Anfrage nicht annehmen');
cb_request_answer($U['ann'], $vo['requests'][0]['id'], true);
t(cb_view($p1, $U['ben'])['my_request']['contact'] === 'ann#1234' && cb_view($p1, $U['ann'])['requests'][0]['contact'] === 'ben#5678', 'nach dem Annehmen: beide sehen den Kontakt');
t(throws(fn() => cb_request_answer($U['ann'], $vo['requests'][0]['id'], false), '/schon entschieden/'), 'Entscheidung nur einmal');
cb_request($U['cat'], $p1, 'Ich teste gern deinen Avatar', 'cat@discord');
$rc = array_values(array_filter(cb_view($p1, $U['ann'])['requests'], fn($x) => $x['name'] === 'Cat Test'))[0];
cb_request_answer($U['ann'], $rc['id'], false);
t(cb_view($p1, $U['cat'])['my_request']['contact'] === '' && cb_view($p1, $U['cat'])['my_request']['status'] === 'declined', 'abgelehnt: kein Kontakt');
// Ratenbegrenzung je Minute
rl_reset();
$hit = false; for ($i = 0; $i < 20; $i++) { try { cb_report($U['dan'], $p2, 'spam', ''); } catch (CbError $e) { if (str_contains($e->getMessage(), 'Zu viele')) $hit = true; } }
t($hit, 'Bremse: höchstens 6 Aktionen je Minute');
// Melden → automatisch ausblenden ab 3 Meldungen
rl_reset();
foreach (['ben', 'cat', 'eve'] as $k) cb_report($U[$k], $p3, 'nsfw', 'unpassend');
t(cb_row($p3)['status'] === 'review' && cb_view($p3, 0) === null, 'ab 3 Meldungen bis zur Prüfung ausgeblendet');
t(cb_report($U['ben'], $p3, 'spam', '') === 'Du hast dieses Gesuch schon gemeldet – danke.', 'doppelte Meldung wird nicht gezählt');
$q = cb_mod_queue();
t(in_array($p3, array_column($q, 'id'), true) && in_array($pF, array_column($q, 'id'), true) && in_array($p2, array_column($q, 'id'), true), 'Warteschlange: gemeldete und gefilterte Gesuche');
cb_mod($p3, 'hide', 'Bitte keine 18+-Inhalte');
t(cb_row($p3)['status'] === 'hidden' && cb_view($p3, $U['ann'])['mod_note'] === 'Bitte keine 18+-Inhalte' && throws(fn() => cb_update($U['ann'], $p3, $good), '/ausgeblendet/'), 'ausblenden: Hinweis für die Person, nicht mehr bearbeitbar');
cb_mod($pF, 'unhide');
t(cb_row($pF)['status'] === 'open', 'freigeben');
cb_mod($p2, 'dismiss');
t(!in_array($p2, array_column(cb_mod_queue(), 'id'), true) && cb_row($p2)['status'] === 'open', 'Meldungen erledigen: bleibt sichtbar');
$al = $db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Kollab-Suche:%'")->fetchColumn();
t((int)$al >= 3, 'Moderation steht im Protokoll der Webseite');
// Eigentümer: schließen, verlängern, Ablauf
rl_reset();
cb_owner_act($U['ann'], $p2, 'close');
t(cb_row($p2)['status'] === 'closed' && !in_array($p2, $ids(cb_list([])), true), 'schließen');
cb_owner_act($U['ann'], $p2, 'extend');
t(cb_row($p2)['status'] === 'open', 'wieder öffnen');
t(throws(fn() => cb_owner_act($U['ben'], $p2, 'close'), '/nicht gefunden/'), 'fremdes Gesuch nicht schließbar');
$db->prepare('UPDATE collab_posts SET expires = ? WHERE id = ?')->execute([time() - 5, $p2]);
t(cb_view($p2, 0)['status'] === 'expired' && !in_array($p2, $ids(cb_list([])), true) && throws(fn() => cb_request($U['eve'], $p2, 'Gern dabei, Musik!', 'eve'), '/nicht \(mehr\) offen/'), 'abgelaufen: nicht mehr in der Liste, keine Anfragen');
$res = cb_task();
t(cb_row($p2)['status'] === 'expired' && str_contains($res, 'abgelaufen'), 'Aufgabe setzt „abgelaufen“: ' . $res);
$db->prepare('UPDATE collab_posts SET updated = ? WHERE id = ?')->execute([time() - 91 * 86400, $p2]);
cb_task();
t(cb_row($p2) === null, 'Aufgabe löscht alte abgelaufene Gesuche nach 90 Tagen');
// 5 offene je Konto
rl_reset();
$db->prepare('UPDATE collab_posts SET created = created - 90000 WHERE user_id = ?')->execute([$U['dan']]);
for ($i = 0; $i < 5; $i++) { $db->prepare('INSERT INTO collab_posts (user_id, title, roles, descr, status, created, updated, expires) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$U['dan'], 'Alt ' . $i, 'other', 'Beschreibung lang genug ' . $i, 'open', time() - 90000, time(), time() + 86400]); }
t(throws(fn() => cb_create($U['dan'], $good), '/offene Gesuche/'), 'höchstens 5 offene Gesuche je Konto');
// Export / Löschen
$ex = cb_export($U['ann']);
t(count($ex['posts']) >= 2 && isset($ex['requests'], $ex['reports']), 'Datenexport: eigene Gesuche');
$me_ex = me_export(user_load($U['ben']));
t(isset($me_ex['collab']['requests'][0]['message']) && isset($me_ex['newsletter']), 'me_export enthält Kollab-Suche und Newsletter');
cb_delete_user($U['ann']);
$c = $db->prepare('SELECT COUNT(*) FROM collab_requests WHERE post_id = ?'); $c->execute([$p1]);
t(cb_row($p1) === null && (int)$c->fetchColumn() === 0, 'Konto gelöscht: Gesuche samt Anfragen weg');
t(cb_user_open($U['dan'], 3) && count(cb_user_open($U['dan'], 3)) === 3, 'offene Gesuche für die Profil-Karte');

// ---------- Newsletter ----------
rl_reset();
$MAIL = [];
$GLOBALS['__news_mail'] = function ($to, $s, $b, $h) use (&$MAIL) { $MAIL[] = ['to' => $to, 'subject' => $s, 'body' => $b, 'hdr' => $h]; return true; };
$dec = function (array $m): string { preg_match_all('/base64\r\n\r\n([A-Za-z0-9+\/=\r\n]+)/', $m['body'], $x); return implode("\n----\n", array_map(fn($p) => base64_decode(str_replace(["\r", "\n"], '', $p)), $x[1])); };
t(throws(fn() => news_subscribe('kein-mail'), '/gültige/'), 'ungültige Adresse abgelehnt');
t(throws(fn() => news_subscribe("a@example.org\r\nBcc: b@example.org"), '/gültige/'), 'Kopfzeilen-Einschleusung abgelehnt');
$g1 = 'gast-' . $tag . '@example.org';
$msg1 = news_subscribe(strtoupper($g1));
$s1 = news_sub_by_email($g1);
t($s1 && $s1['status'] === 'pending' && $s1['email'] === $g1 && count($MAIL) === 1 && $MAIL[0]['to'] === $g1, 'Gast: unbestätigte Anmeldung + Bestätigungs-Mail (Adresse klein)');
preg_match('/newsletter\.php\?c=([0-9a-f]{48})/', $dec($MAIL[0]), $mm); $tok = $mm[1] ?? '';
t($tok !== '' && strpos($s1['confirm_hash'], $tok) === false && $s1['confirm_hash'] === hash('sha256', $tok), 'Bestätigungs-Token nur als SHA-256 gespeichert');
t(news_subscribe($g1) === $msg1 && count($MAIL) === 1, 'zweite Anmeldung innerhalb 10 min: gleiche Antwort, keine zweite Mail');
$issue = news_issue_save(['subject' => 'Test-Ausgabe', 'body' => "# Hallo\n**fett** und [Link](https://example.org/x) und [böse](javascript:alert(1))\n<script>alert(1)</script>\n- eins\n- zwei"], user_load($U['news']));
t(news_issue_queue($issue, user_load($U['news'])) === 0, 'unbestätigte Adressen bekommen nichts (0 Empfänger)');
$db->prepare("UPDATE news_issues SET status = 'draft' WHERE id = ?")->execute([$issue]);
t(news_confirm_find('ff' . substr($tok, 2)) === null && !news_confirm(str_repeat('0', 48)), 'falsches Token bestätigt nichts');
t(news_confirm($tok) && news_sub_by_email($g1)['status'] === 'active' && !news_confirm($tok), 'bestätigt (Token danach verbraucht)');
set_setting('news_guests', '0');
t(throws(fn() => news_subscribe('zwei-' . $tag . '@example.org'), '/angemeldete Konten/'), 'Gäste ausgeschaltet → nur mit Konto');
rl_reset();
$MAIL = [];
news_subscribe('news-' . $tag . '@example.org', $U['news']);
preg_match('/newsletter\.php\?c=([0-9a-f]{48})/', $dec($MAIL[0]), $mm); news_confirm($mm[1]);
t(news_sub_of_user($U['news'])['status'] === 'active', 'Konto: angemeldet und bestätigt');
set_setting('news_guests', '1');
for ($i = 0; $i < 3; $i++) { rl_reset(); $a = 'leser' . $i . '-' . $tag . '@example.org'; $MAIL = []; news_subscribe($a); preg_match('/newsletter\.php\?c=([0-9a-f]{48})/', $dec($MAIL[0]), $mm); news_confirm($mm[1]); }
$html = news_md_html("# Hallo\n**fett** [Link](https://example.org/x) [böse](javascript:alert(1)) <script>alert(1)</script>\n- eins");
t(str_contains($html, '<strong>fett</strong>') && str_contains($html, 'href="https://example.org/x"') && !str_contains($html, 'javascript:') && !str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;') && str_contains($html, '<li>eins</li>'), 'Markdown-lite: fett, https-Link, Liste; javascript: und <script> entschärft');
t(str_contains(news_md_text("[Link](https://example.org/x) **f**"), 'Link (https://example.org/x) f'), 'Text-Fassung der Mail');
t(throws(fn() => news_issue_test($issue, user_load($U['ben'])), '/E-Mail-Adresse/'), 'Testmail nur mit Konto-Adresse');
$MAIL = [];
news_issue_test($issue, user_load($U['news']));
t(count($MAIL) === 1 && $MAIL[0]['to'] === 'news-' . $tag . '@example.org', 'Testmail an die eigene Konto-Adresse');
$total = news_issue_queue($issue, user_load($U['news']));
t($total === 5 && news_issue($issue)['status'] === 'sending', 'Versand gestartet: 5 bestätigte Empfänger');
t(throws(fn() => news_issue_save(['id' => $issue, 'subject' => 'Neu', 'body' => 'Neuer Text ganz lang'], user_load($U['news'])), '/schon im Versand/'), 'im Versand nicht mehr änderbar');
set_setting('news_batch', '2'); set_setting('news_per_hour', '3'); set_setting('news_hour', '');
$MAIL = [];
$r = news_task();
t(count($MAIL) === 2 && str_starts_with($r, '2 gesendet'), 'Teilversand: 2 je Lauf');
$m0 = $MAIL[0]; $body0 = $dec($m0);
t(str_contains($m0['hdr'], 'List-Unsubscribe: <') && str_contains($m0['hdr'], 'List-Unsubscribe-Post: List-Unsubscribe=One-Click') && preg_match('/newsletter\.php\?u=\d+\.[0-9a-f]{32}/', $body0), 'jede Mail: List-Unsubscribe + Abmelde-Link mit Token');
t(str_contains($m0['hdr'], 'From: =?UTF-8?B?') && str_contains($m0['hdr'], '<noreply@'), 'Absender aus der Adresse der Webseite (noreply@…), nicht fest eingetragen');
$MAIL = [];
news_task();
t(count($MAIL) === 1, 'Obergrenze je Stunde (3) greift');
set_setting('news_hour', '');
// Abmelden über den Link einer schon versendeten Mail
preg_match('/newsletter\.php\?u=(\d+\.[0-9a-f]{32})/', $body0, $um); $utok = $um[1];
t(!news_unsubscribe_token(preg_replace('/.$/', 'x', $utok)) && !news_unsubscribe_token('1.' . str_repeat('a', 32)), 'falsches Abmelde-Token wird abgelehnt');
// einen noch nicht bedienten Empfänger abmelden → bekommt nichts mehr
$left = $db->query('SELECT sub_id FROM news_queue WHERE issue_id = ' . (int)$issue . ' ORDER BY sub_id')->fetchAll(PDO::FETCH_COLUMN);
$ls = news_sub((int)$left[0]);
t(news_unsubscribe_token(news_unsub_token($ls)) && news_sub((int)$left[0]) === null, 'Abmelden mit einem Klick löscht die Adresse');
$MAIL = [];
news_task();
$f = news_issue($issue);
t(count($MAIL) === 1 && $f['status'] === 'sent' && (int)$f['sent'] === 4 && !in_array($ls['email'], array_column($MAIL, 'to'), true), 'Rest versendet, abgemeldete Adresse übersprungen, Ausgabe „versendet“');
$lg = array_column(news_log_list(), 'action');
t(in_array('Versand gestartet', $lg, true) && in_array('Versand fertig', $lg, true) && in_array('Teilversand', $lg, true) && in_array('Testmail gesendet', $lg, true), 'Versand-Protokoll');
t(count(news_archive()) === 1 && news_archive()[0]['subject'] === 'Test-Ausgabe', 'Archiv zeigt versendete Ausgabe');
// unbestätigte Anmeldungen nach 48 Std. weg
$db->prepare("INSERT INTO news_subs (email, user_id, status, salt, confirm_hash, created) VALUES (?, 0, 'pending', 'x', 'y', ?)")->execute(['alt-' . $tag . '@example.org', time() - 49 * 3600]);
news_task();
t(news_sub_by_email('alt-' . $tag . '@example.org') === null, 'unbestätigte Anmeldung nach 48 Std. gelöscht');
$cols = db_columns($db, 'news_subs');
t(!array_intersect($cols, ['ip', 'agent', 'opened', 'clicks']), 'keine IP-/Tracking-Spalten');
$ne = news_export($U['news']);
t($ne['email'] === 'news-' . $tag . '@example.org' && $ne['status'] === 'active', 'Export der Anmeldung');
me_privacy_act($U['news'], 'newsletter_off', []);
t(news_sub_of_user($U['news']) === null, 'Datenschutz-Center: Newsletter abmelden');

// ---------- Clubs: Moderations-Dashboard ----------
rl_reset();
$vid = fn(string $k) => 'usr_' . substr(hash('sha256', $k . $tag), 0, 8) . '-1111-2222-3333-' . substr(hash('sha256', 'x' . $k . $tag), 0, 12);
$W = [];
foreach (['owner', 'mod1', 'mod2', 'mem1', 'mem2', 'out', 'site'] as $k) {
    $W[$k] = ['vrc_id' => $vid($k), '_mod' => $k === 'site', '_nsfw' => false];
    nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, \'\', 0, 0, 0, 0)')->execute([$vid($k), 'N-' . $k, time(), time()]);
}
$slug = 'mod-' . $tag;
cl_action($W['owner'], 'create', ['name' => 'Moderations-Test', 'slug' => $slug, 'join_mode' => 'open']);
foreach (['mod1', 'mod2', 'mem1', 'mem2'] as $k) cl_action($W[$k], 'join', ['club' => $slug]);
cl_action($W['owner'], 'mod_role', ['club' => $slug, 'target' => $W['mod1']['vrc_id'], 'role' => 'mod']);
cl_action($W['owner'], 'mod_role', ['club' => $slug, 'target' => $W['mod2']['vrc_id'], 'role' => 'mod']);
$c = cl_get($slug);
t(cl_member((int)$c['id'], $W['mod1']['vrc_id'])['role'] === 'mod' && in_array('role_at', db_columns(nc_db(), 'club_bans'), true) && in_array('club_modlog', db_tables(nc_db()), true), 'Migration clubs_schema3 + Rolle über mod_role');
t(throws(fn() => cl_action($W['mem1'], 'moddash', ['club' => $slug]), '/Club-Leitung/'), 'Dashboard nur für Club-Leitung');
t(throws(fn() => cl_action($W['mod1'], 'mod_role', ['club' => $slug, 'target' => $W['mem1']['vrc_id'], 'role' => 'mod']), '/nur die Besitzer/'), 'Moderation vergibt keine Rollen');
t(throws(fn() => cl_action($W['mod1'], 'mod_ban', ['club' => $slug, 'target' => $W['mod2']['vrc_id'], 'hours' => 24, 'reason' => 'test']), '/niedrigerer Rolle/'), 'Moderation sperrt keine Moderation');
t(throws(fn() => cl_action($W['mod1'], 'mod_ban', ['club' => $slug, 'target' => $W['owner']['vrc_id'], 'hours' => 24, 'reason' => 'test']), '/niedrigerer Rolle/'), 'niemand sperrt die Besitzer:in (Moderation)');
t(throws(fn() => cl_action($W['site'], 'mod_ban', ['club' => $slug, 'target' => $W['owner']['vrc_id'], 'hours' => 24, 'reason' => 'test']), '/niedrigerer Rolle/'), 'auch die Seiten-Moderation sperrt die Besitzer:in nicht');
t(throws(fn() => cl_action($W['mod1'], 'manage', ['club' => $slug, 'do' => 'kick', 'target' => $W['mod2']['vrc_id']]), '/Besitzer/'), 'bisherige Aktion: Moderation entfernt keine Moderation');
t(throws(fn() => cl_action($W['mod1'], 'mod_ban', ['club' => $slug, 'target' => $W['mem1']['vrc_id'], 'hours' => 24, 'reason' => '']), '/Grund/'), 'Sperre im Dashboard braucht einen Grund');
$r = cl_action($W['mod1'], 'mod_ban', ['club' => $slug, 'target' => $W['mem1']['vrc_id'], 'hours' => 24, 'reason' => 'Spam im Feed']);
$b = cl2_ban((int)$c['id'], $W['mem1']['vrc_id']);
t($b && (int)$b['until'] > time() + 23 * 3600 && $b['reason'] === 'Spam im Feed' && $b['role_at'] === 'member' && cl_member((int)$c['id'], $W['mem1']['vrc_id']) === null, 'Moderation sperrt Mitglied: Dauer, Grund, Rolle gemerkt, Mitgliedschaft weg');
t(throws(fn() => cl_action($W['mem1'], 'join', ['club' => $slug]), '/gesperrt/'), 'gesperrt: kein Beitritt');
cl_action($W['owner'], 'ban', ['club' => $slug, 'target' => $W['mod2']['vrc_id'], 'hours' => 0, 'reason' => 'alt']);
t(nc_db()->query("SELECT role_at FROM club_bans WHERE vrc_id = '" . $W['mod2']['vrc_id'] . "'")->fetchColumn() === 'mod', 'bisherige Aktion „ban“: Rolle (mod) gemerkt');
t(throws(fn() => cl_action($W['mod1'], 'unban', ['club' => $slug, 'target' => $W['mod2']['vrc_id']]), '/höher|über/'), 'Moderation hebt die Sperre einer Moderator:in nicht auf (auch nicht über „unban“)');
t(throws(fn() => cl_action($W['mod1'], 'mod_unban', ['club' => $slug, 'target' => $W['mod2']['vrc_id']]), '/über/'), '… und nicht über mod_unban');
$d = cl_action($W['mod1'], 'moddash', ['club' => $slug]);
$byId = []; foreach ($d['members'] as $m) $byId[$m['vrc_id']] = $m;
t($d['my_rank'] === 2 && !$byId[$W['owner']['vrc_id']]['can']['ban'] && $byId[$W['owner']['vrc_id']]['role'] === 'owner' && $byId[$W['mem2']['vrc_id']]['can']['ban'] && !$byId[$W['mem2']['vrc_id']]['can']['roles'] && !$byId[$W['mod1']['vrc_id']]['can']['kick'], 'Dashboard (Moderation): Rechte je Zeile nach Rangfolge');
$bmap = array_column($d['bans'], null, 'vrc_id');
t($bmap[$W['mem1']['vrc_id']]['can_unban'] && !$bmap[$W['mod2']['vrc_id']]['can_unban'] && $bmap[$W['mem1']['vrc_id']]['reason'] === 'Spam im Feed', 'Dashboard: Sperren mit Grund, Aufheben nach Rang');
$do = cl_action($W['owner'], 'moddash', ['club' => $slug]);
$ob = []; foreach ($do['members'] as $m) $ob[$m['vrc_id']] = $m;
t($ob[$W['mod1']['vrc_id']]['can']['roles'] === ['member', 'mod'] && $ob[$W['mod1']['vrc_id']]['can']['ban'] && !$ob[$W['owner']['vrc_id']]['can']['kick'], 'Dashboard (Besitzer:in): Rollen und Sperren für Moderation');
cl_action($W['owner'], 'mod_unban', ['club' => $slug, 'target' => $W['mod2']['vrc_id']]);
t(cl2_ban((int)$c['id'], $W['mod2']['vrc_id']) === null, 'Besitzer:in hebt die Sperre auf');
cl_action($W['mod1'], 'mod_unban', ['club' => $slug, 'target' => $W['mem1']['vrc_id']]);
t(cl2_ban((int)$c['id'], $W['mem1']['vrc_id']) === null, 'Moderation hebt Sperre eines Mitglieds auf');
$acts = array_column($do['log'], 'action');
$log = cl_action($W['owner'], 'moddash', ['club' => $slug])['log'];
$la = array_column($log, 'action');
t(in_array('Rolle', $la, true) && in_array('Sperre', $la, true) && in_array('Sperre aufgehoben', $la, true) && count(array_filter($log, fn($x) => str_contains($x['detail'], 'Grund: Spam im Feed'))) === 1, 'Moderations-Protokoll: Rolle, Sperre (mit Grund), Aufheben');
t($log[0]['actor'] === 'N-mod1' && $log[0]['target'] === 'N-mem1', 'Protokoll mit Namen statt IDs');
$fails0 = count(array_filter($la, fn($x) => $x === 'Sperre'));
try { cl_action($W['mod1'], 'mod_ban', ['club' => $slug, 'target' => $W['owner']['vrc_id'], 'hours' => 1, 'reason' => 'nope']); } catch (Throwable $e) {}
t(count(array_filter(array_column(cl_action($W['owner'], 'moddash', ['club' => $slug])['log'], 'action'), fn($x) => $x === 'Sperre')) === $fails0, 'abgelehnte Aktionen landen nicht im Protokoll');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Club-Moderation'")->fetchColumn() >= 4, 'Club-Moderation auch im Protokoll der Webseite');
cl_action($W['site'], 'mod_role', ['club' => $slug, 'target' => $W['mod1']['vrc_id'], 'role' => 'member']);
t(cl_member((int)$c['id'], $W['mod1']['vrc_id'])['role'] === 'member', 'Seiten-Moderation steht über der Club-Moderation');
t(throws(fn() => cl_action($W['owner'], 'mod_role', ['club' => $slug, 'target' => $W['owner']['vrc_id'], 'role' => 'member'])), 'eigene Rolle / Besitzer:in nicht änderbar');

// ---------- Profil-Karten anordnen ----------
$slugA = 'lay-' . $tag;
me_profile_save($U['dan'], ['public' => 1, 'slug' => $slugA, 'bio' => 'Hallo Welt', 'links' => 'https://example.org/a', 'pub' => ['bio', 'links']]);
$pr = me_public($slugA);
t(!$pr['custom'] && array_column($pr['layout'], 'id') === ['head', 'bio', 'links', 'vrchat', 'status', 'projects'] && $pr['projects'] === [], 'ohne eigene Anordnung: Standard, Kollab-Karte aus');
me_layout_save($U['dan'], ['order' => ['head', 'bio', 'links', 'vrchat', 'status', 'projects'], 'sz' => ['bio' => 's', 'links' => 'xl', 'head' => 'l'], 'on' => ['bio' => 1, 'links' => 1, 'projects' => 1], 'move' => 'links:up']);
$pr = me_public($slugA);
$lay = array_column($pr['layout'], null, 'id');
t($pr['custom'] && array_column($pr['layout'], 'id')[1] === 'links' && $lay['bio']['sz'] === 's' && $lay['links']['sz'] === 'xl' && $lay['head']['sz'] === 'l', 'Reihenfolge (↑), Größen gespeichert');
t($lay['head']['on'] && !$lay['vrchat']['on'] && $lay['projects']['on'] && count($pr['projects']) === 5, 'Kopf immer sichtbar, nicht angehakte Karten aus, Kollab-Karte zeigt offene Gesuche');
me_layout_save($U['dan'], ['order' => array_column($pr['layout'], 'id'), 'sz' => ['bio' => 'huge'], 'on' => ['bio' => 1, 'links' => 1], 'move' => 'head:up']);
$pr2 = me_public($slugA);
t(array_column($pr2['layout'], 'id')[0] === 'head' && array_column($pr2['layout'], null, 'id')['bio']['sz'] === 's', 'erste Karte nach oben: nichts passiert; ungültige Größe → alte Größe');
t(me_layout_fill(['head' => 3, 'bio' => 1, 'links' => 2]) === ['head' => 3, 'bio' => 1, 'links' => 4] && me_layout_fill(['a' => 4, 'b' => 2, 'c' => 2]) === ['a' => 4, 'b' => 2, 'c' => 2]
    && me_layout_fill(['a' => 4, 'b' => 1, 'c' => 2, 'd' => 2]) === ['a' => 4, 'b' => 1, 'c' => 3, 'd' => 4] && me_layout_fill(['a' => 3, 'b' => 3]) === ['a' => 4, 'b' => 4], 'keine Lücke rechts in keiner Reihe (Reihenfolge bleibt)');
t(stripos(json_encode($pr2), 'mail') === false && stripos(json_encode($pr2), 'nsfw') === false, 'Profil-Daten ohne E-Mail/NSFW');

// ---------- HTTP (eingebauter PHP-Server, gleiche Datenbank) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$mailfile = $tmp . '/mails.jsonl';
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $GLOBALS["__news_mail"] = function ($to, $s, $b, $h) { file_put_contents(' . var_export($mailfile, true) . ', json_encode(["to" => $to, "body" => $b, "hdr" => $h]) . "\n", FILE_APPEND); return true; };'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["collab.php", "newsletter.php", "u.php", "me.php", "admin.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '2']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    rl_reset();
    $r = req('/collab.php');
    t($r['code'] === 200 && str_contains($r['body'], 'class="cb-grid nx-masonry"') && str_contains($r['body'], 'Alt 0') && preg_match('/class="cb-card sz-(s|m|l|xl)/', $r['body']), 'Liste für Gäste: 4er-Raster mit sz-Karten');
    $cnt = fn() => (int)site_db()->query('SELECT COUNT(*) FROM collab_posts')->fetchColumn();
    $before = $cnt();
    $form = ['action' => 'save', 'id' => 0, 'title' => 'HTTP-Gesuch <script>', 'roles' => ['artist'], 'descr' => 'Beschreibung über das Formular, lang genug.', 'timeframe' => 'week', 'comp' => 'trade', 'contact' => 'eve#1'];
    $r = req('/collab.php', '', $form, $same);
    t($r['code'] !== 200 && $cnt() === $before, 'ohne Anmeldung: kein Gesuch');
    $je = $login('eve');
    $r = req('/collab.php', $je, $form, ['Origin: https://boese.example']);
    t($r['code'] === 403 && $cnt() === $before, 'fremde Herkunft: 403');
    $r = req('/collab.php', $je, $form, $same);
    preg_match('/Location: collab\.php\?id=(\d+)/', $r['head'], $mm); $hid = (int)($mm[1] ?? 0);
    t($r['code'] === 302 && $hid > 0 && $cnt() === $before + 1, 'angemeldet: Gesuch angelegt (Weiterleitung)');
    $r = req('/collab.php?id=' . $hid, $je);
    t(str_contains($r['body'], 'HTTP-Gesuch &lt;script&gt;') && !str_contains($r['body'], 'HTTP-Gesuch <script>') && str_contains($r['body'], 'Gesuch veröffentlicht'), 'Ansicht maskiert, Rückmeldung nach dem Speichern');
    $r = req('/collab.php?id=' . $hid);
    t(!str_contains($r['body'], 'eve#1') && str_contains($r['body'], 'Anmelden'), 'Gast: kein Kontakt, Hinweis zum Anmelden');
    $jc = $login('cat');
    req('/collab.php', $jc, ['action' => 'request', 'id' => $hid, 'message' => 'Ich zeichne gern Texturen!', 'contact' => 'cat#9'], $same);
    $r = req('/collab.php?id=' . $hid, $je);
    t(str_contains($r['body'], 'Ich zeichne gern Texturen!') && !str_contains($r['body'], 'cat#9'), 'Eigentümer:in sieht Anfrage, Kontakt erst nach dem Annehmen');
    $r = req('/collab.php?new=1');
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next='), 'Formular ohne Anmeldung → Anmeldung');

    // Newsletter-Seite
    @unlink($mailfile);
    $r = req('/newsletter.php');
    t($r['code'] === 200 && str_contains($r['body'], 'name="consent"') && str_contains($r['body'], 'Archiv') && str_contains($r['body'], 'Test-Ausgabe'), 'Newsletter-Seite: Formular mit Einwilligung, Archiv');
    $ga = 'http-' . $tag . '@example.org';
    $r = req('/newsletter.php', '', ['email' => $ga, 'do' => 'on'], $same);
    t(!is_file($mailfile) && str_contains($r['body'], 'Einwilligung') === false && str_contains($r['body'], 'bestätige'), 'ohne Häkchen keine Anmeldung');
    $r = req('/newsletter.php', '', ['email' => $ga, 'do' => 'on', 'consent' => '1', 'website' => 'http://spam'], $same);
    t(!is_file($mailfile), 'Honigtopf-Feld: keine Anmeldung');
    $r = req('/newsletter.php', '', ['email' => $ga, 'do' => 'on', 'consent' => '1'], ['Origin: https://boese.example']);
    t($r['code'] === 403 && !is_file($mailfile), 'fremde Herkunft: 403');
    $r = req('/newsletter.php', '', ['email' => $ga, 'do' => 'on', 'consent' => '1'], $same);
    $mails = is_file($mailfile) ? array_map(fn($l) => json_decode($l, true), file($mailfile, FILE_IGNORE_NEW_LINES)) : [];
    t(count($mails) === 1 && str_contains($r['body'], 'Fast geschafft'), 'Gast-Anmeldung: Bestätigungs-Mail');
    preg_match('/newsletter\.php\?c=([0-9a-f]{48})/', $dec($mails[0] ?? ['body' => '']), $mm); $ht = $mm[1] ?? '';
    $r = req('/newsletter.php?c=' . $ht);
    t($r['code'] === 200 && str_contains($r['body'], 'Anmeldung bestätigen') && news_sub_by_email($ga)['status'] === 'pending', 'Link öffnen bestätigt noch nicht (Link-Vorschau sicher)');
    $r = req('/newsletter.php?c=' . $ht, '', [], ['Origin: https://boese.example']);
    t($r['code'] === 403 && news_sub_by_email($ga)['status'] === 'pending', 'Bestätigen von fremder Seite: 403');
    $r = req('/newsletter.php?c=' . $ht, '', [], $same);
    t(str_contains($r['body'], 'Bestätigt') && news_sub_by_email($ga)['status'] === 'active', 'Knopf „Bestätigen“ (POST): aktiv');
    $sub = news_sub_by_email($ga);
    $r = req('/newsletter.php?u=' . rawurlencode(news_unsub_token($sub)), '', ['List-Unsubscribe' => 'One-Click']);
    t($r['code'] === 200 && trim($r['body']) === 'abgemeldet' && news_sub_by_email($ga) === null, 'One-Click-Abmeldung (RFC 8058, POST ohne Herkunft)');
    $r = req('/newsletter.php?u=' . rawurlencode(news_unsub_token($sub)));
    t($r['code'] === 404 && str_contains($r['body'], 'ungültig'), 'Abmelde-Link danach ungültig (404)');

    // Profil: Anordnung über me.php, Darstellung auf u.php
    $jd = $login('dan');
    $r = req('/me.php?tab=profile', $jd);
    t(str_contains($r['body'], 'id="layout"') && str_contains($r['body'], 'nach oben') && str_contains($r['body'], 'name="sz[bio]"'), 'Mein Bereich: Anordnung mit ↑/↓-Knöpfen und Größen');
    $lf = ['tab' => 'profile', 'action' => 'layout', 'order' => ['head', 'links', 'bio', 'vrchat', 'status', 'projects'], 'sz' => ['head' => 'xl', 'links' => 'm', 'bio' => 's', 'projects' => 'm'], 'on' => ['links' => 1, 'bio' => 1, 'projects' => 1], 'move' => 'bio:up'];
    $r = req('/me.php', $jd, $lf, ['Origin: https://boese.example']);
    t($r['code'] === 403, 'Anordnung von fremder Seite: 403');
    $r = req('/me.php', $jd, $lf, $same);
    t(str_contains($r['body'], 'Karte verschoben') && str_contains($r['body'], 'autofocus'), 'verschoben, Fokus bleibt auf dem Knopf (Tastatur)');
    $r = req('/u.php?n=' . $slugA);
    preg_match_all('/<section class="up-card sz-(s|m|l|xl)" data-w="([a-z]+)"/', $r['body'], $cm);
    $sum = array_sum(array_map(fn($s) => ['s' => 1, 'm' => 2, 'l' => 3, 'xl' => 4][$s], $cm[1]));
    t($cm[2] === ['head', 'bio', 'links', 'projects'] && $cm[1][0] === 'xl' && $cm[1][1] === 's' && $sum % 4 === 0, 'u.php: Reihenfolge und Größen der Person, letzte Reihe ohne Lücke ' . json_encode($cm[1]));
    t(str_contains($r['body'], 'Kollab-Gesuche') && str_contains($r['body'], 'collab.php?id='), 'u.php: Karte „Kollab-Gesuche“');

    // Admin: Rechte
    $jb = $login('ben');
    $r = req('/admin.php', $jb, ['tab' => 'newsletter', 'action' => 'news_settings', 'news_guests' => '0'], $same);
    t($r['code'] === 403 && setting('news_guests', '1') === '1', 'Admin: Newsletter-Einstellungen ohne Recht → 403');
    $jn = $login('news');
    $r = req('/admin.php?tab=newsletter', $jn);
    t($r['code'] === 200 && str_contains($r['body'], 'name="subject"') && str_contains($r['body'], 'Versand-Protokoll'), 'Admin → Newsletter mit Recht newsletter.manage');
    $r = req('/admin.php', $jn, ['tab' => 'newsletter', 'action' => 'news_preview', 'id' => 0, 'subject' => 'Vorschau-Test', 'body' => "## Hi\n<img src=x onerror=alert(1)>"], $same);
    $r = req('/admin.php?tab=newsletter', $jn);
    t(str_contains($r['body'], 'sandbox=""') && str_contains($r['body'], 'srcdoc=') && !str_contains($r['body'], '<img src=x onerror'), 'Vorschau im abgeschotteten iframe, Inhalt maskiert');
    $r = req('/admin.php?tab=collab', $jn);
    t(!str_contains($r['body'], 'Warteschlange'), 'Kollab-Moderation nicht ohne collab.moderate');
    $jm = $login('mod');
    $r = req('/admin.php?tab=collab', $jm);
    t($r['code'] === 200 && (str_contains($r['body'], 'Warteschlange') || str_contains($r['body'], 'Zu prüfen')), 'Admin → Kollab-Suche mit collab.moderate');
    $r = req('/admin.php', $jb, ['tab' => 'collab', 'action' => 'cb_mod', 'id' => $hid, 'do' => 'delete'], $same);
    t($r['code'] === 403 && cb_row($hid) !== null, 'Kollab-Moderation ohne Recht → 403');
    $r = req('/admin.php', $jm, ['tab' => 'collab', 'action' => 'cb_mod', 'id' => $hid, 'do' => 'hide', 'note' => 'Test'], $same);
    t($r['code'] === 302 && cb_row($hid)['status'] === 'hidden', 'Kollab-Moderation mit Recht: ausgeblendet');
} finally {
    proc_terminate($proc);
    foreach (['community_wordfilter', 'news_guests', 'news_hour', 'news_hour_n'] as $k) set_setting($k, '');
    rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
