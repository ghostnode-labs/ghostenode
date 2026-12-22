<?php
/**
 * Tests für Webseite 9.4: Archiv aller Versionen und Ankündigungen (archiv.php), Rückmelde-Center für Ideen und Fehler (feedback.php,
 * Admin → Rückmeldungen / Archiv) und die offene API-Dokumentation mit Spielwiese (api.php, webapi_docs.php) – nur Testdaten,
 * GitHub-Antworten kommen aus gefüllten Zwischenspeicher-Dateien (kein Netz), kein echtes Konto.
 *   php tools/tests/web94_test.php              (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/web94_test.php       (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port). NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnw94-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data/cache', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/archive.php';
require_once $root . '/inc/modules/feedback.php';
require_once $root . '/inc/modules/webapi.php';
require_once $root . '/inc/modules/webapi_docs.php';
require $root . '/inc/core/tasks.php';
require_once $root . '/inc/core/accounts.php';
acc_schema();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n, $r; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) { $fails++; if (getenv('DEBUG') && is_array($r ?? null) && isset($r['head'])) echo '   → ' . substr(str_replace("\n", ' ', $r['head'] . substr(strip_tags($r['body']), 0, 400)), 0, 700) . "\n"; } }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function q1(string $sql, array $a = []) { $st = site_db()->prepare($sql); $st->execute($a); $v = $st->fetchColumn(); $st->closeCursor(); return $v; }
function day_reset(int ...$uids): void { foreach ($uids as $u) fb_db()->prepare('UPDATE feedback_items SET created = created - 172800 WHERE user_id = ?')->execute([$u]); }
function rl_reset(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
me_schema(); ar_schema(); fb_schema();
$tag = bin2hex(random_bytes(3));
$mkrole = function (array $perms) use ($db, $tag) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['W94' . $tag . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rPlain = $mkrole([]); $rFb = $mkrole(['admin.access', 'feedback.manage']); $rAr = $mkrole(['admin.access', 'archive.manage']);
$U = [];
foreach (['ann' => $rPlain, 'ben' => $rPlain, 'cat' => $rPlain, 'dan' => $rPlain, 'fb' => $rFb, 'ar' => $rAr] as $k => $r) $U[$k] = auth_create($k . $tag, 'Test-Passwort-123!', $r, ucfirst($k) . ' ' . $tag);
$actor = fn(string $k) => user_load($U[$k]);

// ---------- Rechte, Seiten, Aufgaben, Tabellen ----------
t(isset(PERMISSIONS['archive.manage'], PERMISSIONS['feedback.manage']), 'neue Rechte archive.manage + feedback.manage (' . $engine . ')');
t(isset(PAGE_DEFAULTS['archiv.php'], PAGE_DEFAULTS['feedback.php']) && PAGE_DEFAULTS['archiv.php'][4] === 'public', 'Seitenregister: archiv.php, feedback.php');
t(isset(TASKS['feedback']), 'Aufgabe „feedback“');
$tabs = db_tables($db);
t(in_array('archive_notes', $tabs, true) && in_array('feedback_items', $tabs, true) && in_array('feedback_votes', $tabs, true) && in_array('feedback_replies', $tabs, true), 'Tabellen angelegt');
$src = '';
foreach (['archiv.php', 'feedback.php', 'api.php', 'inc/modules/archive.php', 'inc/modules/feedback.php', 'inc/modules/webapi_docs.php', 'inc/admin/w94_tab.php'] as $f) $src .= file_get_contents($root . '/' . $f);
preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $src, $m);
t(!$m[0], 'keine fest eingetragene E-Mail-Adresse im Code ' . json_encode($m[0]));

// ---------- Archiv: Quellen (Zwischenspeicher gefüllt, kein Netz) ----------
$rel = fn(string $v, string $date, string $body, bool $pre = false) => ['v' => $v, 'date' => $date, 'url' => 'https://github.com/x/y/releases/tag/' . $v, 'body' => $body, 'pre' => $pre,
    'assets' => [['name' => 'Setup.exe', 'url' => 'https://github.com/x/y/releases/download/' . $v . '/Setup.exe', 'size' => 5242880, 'sha256' => '', 'downloads' => 3], ['name' => 'evil', 'url' => 'https://evil.example/x', 'size' => 1, 'sha256' => '', 'downloads' => 0]]];
$vrcBody = "## VRC Nexus 11.2.0\n### New in 11.2.0 – Super-Uhr\n- Neue **Uhr** für die Chatbox\n- 🔞 Geheimes Detail mit Namen\n  - Unterpunkt mit mehr Geheimnis\n- Marktplatz bekommt `Filter`\n### 🔞 Bereich\n- alles Geheime hier\n### Sonst\n- Kleinigkeit\n\n| File | Size |\n|---|---|\n| Setup.exe | 5 MB |\n";
file_put_contents(DATA_DIR . '/cache/changelog_releases.json', json_encode([
    $rel('11.2.0', '2026-11-28T10:00:00Z', $vrcBody), $rel('11.1.0', '2026-10-01T10:00:00Z', "### New in 11.1.0 – OSC-Werkzeug\n- OSC Debugger"), $rel('10.0.0', '2025-03-05T10:00:00Z', "### New in 10.0.0\n- Alter Eintrag")]));
file_put_contents(DATA_DIR . '/cache/releases_d2.json', json_encode([$rel('1.4.0', '2026-11-20T10:00:00Z', "### New in 1.4.0 – Beutefilter\n- Schneller Tresor"), $rel('1.3.0-beta', '2026-09-01T10:00:00Z', '### Beta', true)]));
file_put_contents(DATA_DIR . '/cache/releases_bot.json', json_encode([$rel('2.9.0', '2026-11-25T10:00:00Z', "### New in 2.9.0 – Umfragen\n- Neue Umfragen")]));
foreach (['changelog_releases', 'releases_d2', 'releases_bot'] as $c) touch(DATA_DIR . '/cache/' . $c . '.json');
$all = ar_entries();
t(count($all) === 6 && array_column(array_slice($all, 0, 2), 'p') === ['vrc', 'bot'], 'Archiv: 6 Einträge aus VRC Nexus, D2 Nexus, Bot – neueste zuerst ' . json_encode(array_column($all, 'v')));
t(count(ar_entries(['d2'])) === 2 && ar_entries(['d2'])[1]['pre'] === true, 'Quelle je Produkt, Vorabversion markiert');
t(ar_title('vrc', '11.2.0', $vrcBody) === 'Super-Uhr' && ar_title('vrc', '10.0.0', "### New in 10.0.0\n- x") === 'VRC Nexus 10.0.0', 'Titel aus der Überschrift, sonst „Produkt Version“');

// ---------- Archiv: 🔞-Schutz ----------
$cl = ar_nsfw_clean($vrcBody);
t(!str_contains($cl, 'Geheimes Detail') && !str_contains($cl, 'Unterpunkt') && !str_contains($cl, 'alles Geheime') && str_contains($cl, '🔞 ***') && str_contains($cl, 'Kleinigkeit') && str_contains($cl, 'Uhr'), '🔞-Zeilen, Unterpunkte und Abschnitte werden zu „🔞 ***“, Rest bleibt');
[, $html] = ar_render($all[2] ?? $all[0]);
$e0 = ar_find('vrc', '11.2.0');
[, $html] = ar_render($e0);
t(!str_contains($html, 'Geheimes') && !str_contains($html, 'Unterpunkt') && str_contains($html, '🔞 ***') && !str_contains($html, '<table'), 'gerenderte Seite ohne 🔞-Details und ohne Download-Tabelle');
t(!str_contains(ar_plain($vrcBody), 'Geheimes') && !str_contains(ar_excerpt($vrcBody, 500), 'Geheimes'), 'Auszug und Suchtext ohne 🔞-Details');
t(ar_filter($all, ['q' => 'Geheimes']) === [] && ar_filter($all, ['q' => 'Uhr']) !== [], 'Suche findet 🔞-Details nicht');

// ---------- Archiv: Filter, Dauerlink ----------
t(count(ar_filter($all, ['p' => 'vrc'])) === 3 && count(ar_filter($all, ['year' => 2025])) === 1 && count(ar_filter($all, ['p' => 'vrc', 'year' => 2026])) === 2, 'Filter: Produkt, Jahr');
t(count(ar_filter($all, ['q' => 'osc debugger'])) === 1 && count(ar_filter($all, ['q' => 'umfragen 2.9'])) === 1 && ar_filter($all, ['q' => 'gibtesnicht']) === [], 'Suche: alle Wörter, Titel und Text');
t(ar_years($all) === [2026, 2025], 'Jahre');
$f1 = ar_find('vrc', '11.1.0');
t($f1 && $f1['newer']['v'] === '11.2.0' && $f1['older']['v'] === '10.0.0' && ar_find('vrc', '99.9.9') === null && ar_find('xyz', '1') === null && ar_find('vrc', str_repeat('a', 200)) === null, 'Dauerlink: Nachbarn, unbekannt → null');
t(ar_link($f1) === 'archiv.php?p=vrc&v=11.1.0', 'Dauerlink-Form');

// ---------- Archiv: eigene Einträge ----------
t(throws(fn() => ar_note_save(['product' => 'vrc', 'title' => 'Hallo Welt', 'body' => 'Langer Text hier.', 'date' => '2026-11-01'], $actor('ar')), '/Webseite/'), 'Produkt nur Webseite/Ankündigung');
t(throws(fn() => ar_note_save(['product' => 'web', 'title' => 'ab', 'body' => 'Langer Text hier.', 'date' => '2026-11-01'], $actor('ar')), '/Titel/'), 'Titel zu kurz');
t(throws(fn() => ar_note_save(['product' => 'web', 'title' => 'Gutes Update', 'body' => 'kurz', 'date' => '2026-11-01'], $actor('ar')), '/Text/'), 'Text zu kurz');
t(throws(fn() => ar_note_save(['product' => 'web', 'title' => 'Gutes Update', 'body' => 'Langer Text hier.', 'date' => '01.11.2026'], $actor('ar')), '/Datum/'), 'Datum nur JJJJ-MM-TT');
[$n1, $hint] = ar_note_save(['product' => 'web', 'title' => 'Neues Archiv für Äpfel', 'body' => "### Neu\n- Archiv-Seite\n- 🔞 Geheimnis\n", 'date' => '2026-11-29', 'published' => 1], $actor('ar'));
[$n2] = ar_note_save(['product' => 'web', 'title' => 'Neues Archiv für Äpfel', 'body' => 'Zweiter Eintrag am selben Tag.', 'date' => '2026-11-29', 'published' => 1], $actor('ar'));
[$n3] = ar_note_save(['product' => 'news', 'title' => 'Wartungsfenster', 'body' => 'Am Sonntag gibt es eine kurze Wartung.', 'date' => '2026-11-30', 'published' => 1], $actor('ar'));
[$n4] = ar_note_save(['product' => 'news', 'title' => 'Entwurf geheim', 'body' => 'Noch nicht veröffentlicht.', 'date' => '2026-12-01'], $actor('ar'));
$r1 = ar_note($n1); $r2 = ar_note($n2);
t($hint !== '' && !str_contains($r1['body'], 'Geheimnis') && str_contains($r1['body'], '🔞 ***'), 'Speichern entfernt 🔞-Details (mit Hinweis)');
t($r1['slug'] === '20261129-neues-archiv-fuer-aepfel' && $r2['slug'] === '20261129-neues-archiv-fuer-aepfel-2', 'Kürzel: Datum + Titel, eindeutig');
$all2 = ar_entries();
t(count($all2) === 9 && $all2[0]['v'] === ar_note($n3)['slug'] && !in_array(ar_note($n4)['slug'], array_column($all2, 'v'), true), 'Ankündigungen/Webseite im Archiv, Entwurf nicht');
t(ar_find('web', $r1['slug'])['kind'] === 'web' && ar_find('news', ar_note($n3)['slug'])['kind'] === 'announce' && ar_find('web', ar_note($n4)['slug']) === null, 'Dauerlink für eigene Einträge');
ar_note_save(['product' => 'web', 'title' => 'Neues Archiv für Äpfel', 'body' => 'Jetzt ein Entwurf.', 'date' => '2026-11-29'], $actor('ar'), $n2);
t(ar_find('web', $r2['slug']) === null && ar_note($n2)['slug'] === $r2['slug'], 'Bearbeiten behält das Kürzel (Dauerlink bleibt), Entwurf verschwindet');
ar_note_delete($n4);
t(ar_note($n4) === null, 'Löschen');

// ---------- Rückmelde-Center: Melden ----------
rl_reset();
$good = ['kind' => 'idea', 'product' => 'vrc', 'title' => 'Wetter-Widget wünschenswert', 'body' => "Ich würde gern das Wetter im Dashboard sehen.\nGern mit Vorhersage.", 'app_version' => '11.2.0'];
t(throws(fn() => fb_create(0, $good), '/anmelden/'), 'ohne Konto keine Meldung');
t(throws(fn() => fb_create($U['ann'], array_merge($good, ['kind' => 'x'])), '/Idee oder Fehler/'), 'Art prüfen');
t(throws(fn() => fb_create($U['ann'], array_merge($good, ['product' => 'x'])), '/Produkt/'), 'Produkt prüfen');
t(throws(fn() => fb_create($U['ann'], array_merge($good, ['title' => 'kurz'])), '/Titel/'), 'Titel zu kurz');
t(throws(fn() => fb_create($U['ann'], array_merge($good, ['body' => 'zu kurz'])), '/Beschreibung/'), 'Beschreibung zu kurz');
t(throws(fn() => fb_create($U['ann'], array_merge($good, ['app_version' => '<b>1</b>'])), '/Version/'), 'Version nur Zeichen aus Ziffern/Buchstaben');
rl_reset();
$i1 = fb_create($U['ann'], $good);
$i2 = fb_create($U['ben'], array_merge($good, ['title' => 'Wetter im Dashboard bitte', 'body' => 'Das gleiche wie die andere Idee, nur anders gesagt.']));
$b1 = fb_create($U['ann'], ['kind' => 'bug', 'product' => 'web', 'title' => 'Seite lädt nicht richtig', 'body' => "Beim Öffnen der Kalender-Seite sehe ich nur Weiß.\nPasswort steht hier nicht.", 'app_version' => '']);
$r = fb_row($i1);
t($r['status'] === 'new' && (int)$r['hold'] === 0 && (int)$r['votes'] === 0 && $r['app_version'] === '11.2.0' && $r['title'] === $good['title'], 'Meldung gespeichert (Status neu)');
t(throws(fn() => fb_create($U['ann'], $good), '/heute schon geschickt/'), 'Doppelte Meldung am selben Tag abgelehnt');
rl_reset();
for ($k = 0; $k < 2; $k++) fb_create($U['cat'], array_merge($good, ['title' => 'Idee Nummer ' . $k . ' von cat']));
$c3 = fb_create($U['cat'], array_merge($good, ['title' => 'Idee Nummer 3 von cat']));
fb_create($U['cat'], array_merge($good, ['title' => 'Idee Nummer 4 von cat']));
fb_create($U['cat'], array_merge($good, ['title' => 'Idee Nummer 5 von cat']));
t(throws(fn() => fb_create($U['cat'], array_merge($good, ['title' => 'Idee Nummer 6 von cat'])), '/Heute schon 5/'), 'höchstens ' . FB_MAX_NEW_DAY . ' Meldungen je 24 Std.');
rl_reset();
$many = 0; try { for ($k = 0; $k < 9; $k++) { fb_create($U['dan'], array_merge($good, ['title' => 'Schnell Nummer ' . $k . ' dan'])); $many++; } } catch (FbError $e) {}
t($many < 9, 'Bremse je Minute greift (' . $many . ' erlaubt)');
rl_reset();
// Wortfilter
set_setting('community_wordfilter', 'schimpfwort');
$h1 = fb_create($U['ben'], array_merge($good, ['title' => 'Mit Schimpfwort drin hier', 'body' => 'Dieser Text enthält ein Schimpfwort und wird angehalten.']));
t((int)fb_row($h1)['hold'] === 1 && fb_view($h1, $U['ann'], false) === null && fb_view($h1, $U['ben'], false) !== null && fb_view($h1, $U['fb'], true) !== null, 'Wortfilter hält zurück: nur Eigentümer:in und Team sehen es');
set_setting('community_wordfilter', '');

// ---------- Sichtbarkeit ----------
$pubIds = array_column(fb_list(['kind' => 'idea'], 0, false), 'id');
t(in_array($i1, $pubIds, true) && !in_array($b1, $pubIds, true) && !in_array($h1, $pubIds, true), 'öffentliche Liste: Ideen ja, Fehler und zurückgehaltene nein');
$gv = fb_view($i1, 0, false);
t($gv && $gv['author'] === '' && $gv['has_shot'] === false && $gv['own'] === false, 'Gast sieht Idee ohne Namen');
t(fb_view($b1, 0, false) === null && fb_view($b1, $U['ben'], false) === null && fb_view($b1, $U['ann'], false) !== null && fb_view($b1, $U['fb'], true) !== null, 'Fehlermeldung: nur Eigentümer:in und Team');
t(fb_view($i1, $U['ann'], false)['author'] !== '' && fb_view($i1, $U['fb'], true)['author'] !== '' && fb_view($i1, $U['ben'], false)['author'] === '', 'Name nur für Eigentümer:in und Team');
$mine = fb_list(['mine' => 1], $U['ann'], false);
t(count($mine) === 2 && in_array($b1, array_column($mine, 'id'), true), 'Meine Meldungen: Ideen und Fehler');
t(count(fb_list(['kind' => 'idea', 'q' => 'Wetter'], 0, false)) >= 2 && fb_list(['kind' => 'idea', 'q' => 'zzzqqq'], 0, false) === [], 'Suche in Titel und Text');
t(count(fb_list(['kind' => 'idea', 'q' => '%zzz'], 0, false)) === 0 && count(fb_list(['kind' => 'idea', 'q' => '%_'], 0, false)) === count(fb_list(['kind' => 'idea'], 0, false)), 'Suche: Platzhalter % und _ werden nicht zum Joker');

// ---------- Abstimmen ----------
rl_reset();
t(throws(fn() => fb_vote(0, $i1), '/anmelden/'), 'Abstimmen nur angemeldet');
t(throws(fn() => fb_vote($U['ann'], $i1), '/eigene Idee/'), 'nicht für die eigene Idee');
t(throws(fn() => fb_vote($U['ben'], $b1), '/nicht gefunden/'), 'Fehlermeldungen von anderen sind nicht abstimmbar (nicht sichtbar)');
[$on, $cnt] = fb_vote($U['ben'], $i1);
t($on === true && $cnt === 1 && (int)fb_row($i1)['votes'] === 1, 'eine Stimme');
[$on, $cnt] = fb_vote($U['cat'], $i1);
t($cnt === 2, 'zweite Person: 2 Stimmen');
[$on, $cnt] = fb_vote($U['ben'], $i1);
t($on === false && $cnt === 1, 'noch einmal = Stimme zurück (eine Stimme je Konto)');
fb_vote($U['ben'], $i1);
t((int)q1('SELECT COUNT(*) FROM feedback_votes WHERE item_id = ? AND user_id = ?', [$i1, $U['ben']]) === 1, 'in der Datenbank höchstens eine Zeile je Konto und Idee');
try { $db->prepare('INSERT INTO feedback_votes (item_id, user_id, created) VALUES (?,?,?)')->execute([$i1, $U['ben'], time()]); $dupe = false; } catch (PDOException $e) { $dupe = true; }
t($dupe, 'Primärschlüssel verhindert doppelte Stimmen (' . $engine . ')');
t(throws(fn() => fb_vote($U['ben'], $h1), '/eigene/'), 'eigene (zurückgehaltene) Idee: nicht abstimmbar');
t(throws(fn() => fb_vote($U['cat'], $h1), '/nicht gefunden/'), 'zurückgehaltene Idee für andere unsichtbar');

// ---------- Team: Status, Antwort, Zusammenführen ----------
rl_reset();
t(throws(fn() => fb_set_status($i1, 'planned', $actor('ann')), '/Recht/'), 'Status ohne Recht abgelehnt');
t(throws(fn() => fb_reply($i1, 'Hallo', $actor('ben')), '/Recht/'), 'Antwort ohne Recht abgelehnt');
t(throws(fn() => fb_merge($i2, $i1, $actor('ann')), '/Recht/'), 'Zusammenführen ohne Recht abgelehnt');
t(throws(fn() => fb_set_status($i1, 'quatsch', $actor('fb')), '/Status/'), 'unbekannter Status');
fb_set_status($i1, 'checked', $actor('fb')); fb_set_status($i1, 'planned', $actor('fb'));
fb_reply($i1, 'Danke, steht auf der Liste.', $actor('fb'));
$v = fb_view($i1, $U['ben'], false);
t($v['status'] === 'planned' && count($v['replies']) === 1 && $v['replies'][0]['body'] === 'Danke, steht auf der Liste.' && !isset($v['replies'][0]['user_id']), 'Status und Antwort sichtbar (ohne Namen der Teamperson)');
// zweite Idee bekommt Stimmen (cat stimmt für beide), dann zusammenführen
fb_vote($U['cat'], $i2); fb_vote($U['dan'], $i2); rl_reset();
$vo = (int)fb_row($i1)['votes'];
$msg = fb_merge($i2, $i1, $actor('fb'));
$rowT = fb_row($i1); $rowS = fb_row($i2);
t((int)$rowS['merged_into'] === $i1 && (int)$rowS['votes'] === 0 && (int)$rowT['votes'] === 3 && $vo === 2, 'Duplikat: Stimmen wandern, jede Person zählt einmal (cat nur einmal) – ' . $msg);
t(!in_array($i2, array_column(fb_list(['kind' => 'idea'], 0, false), 'id'), true) && fb_view($i2, $U['ben'], false)['merged_into'] === $i1, 'zusammengeführte Idee nicht mehr in der Liste, Ansicht verweist aufs Ziel');
t(throws(fn() => fb_vote($U['ann'], $i2), '/zusammengeführt/'), 'auf zusammengeführte Idee kann man nicht abstimmen');
t(throws(fn() => fb_merge($i1, $i2, $actor('fb')), '/Kreisverweis/'), 'Kreisverweis verhindert');
t(throws(fn() => fb_merge($i1, $b1, $actor('fb')), '/Ideen mit Ideen/'), 'nur gleiche Art zusammenführen');
t(throws(fn() => fb_merge($i1, $i1, $actor('fb')), '/sich selbst/'), 'nicht mit sich selbst');
fb_set_status($i1, 'done', $actor('fb'));
t(throws(fn() => fb_vote($U['dan'], $i1), '/nicht mehr/'), 'bei erledigten Ideen keine Abstimmung mehr');
fb_set_status($i1, 'planned', $actor('fb'));
fb_moderate($i1, 'hide', $actor('fb'));
t(fb_view($i1, $U['ben'], false) === null && fb_view($i1, $U['ann'], false) !== null, 'ausgeblendet: nur Eigentümer:in und Team');
fb_moderate($i1, 'unhide', $actor('fb'));
t(fb_view($i1, $U['ben'], false) !== null, 'wieder freigegeben');
t(fb_counts()['ideas'] >= 3, 'Zähler für das Admin-Dashboard');

// ---------- Bearbeiten / Löschen ----------
rl_reset();
t(throws(fn() => fb_update($U['ben'], $i1, ['title' => 'Fremd geändert hier']), '/nicht gefunden/'), 'fremde Meldung nicht änderbar');
t(throws(fn() => fb_update($U['ann'], $i1, ['title' => 'Eigene Änderung hier']), '/bearbeitet/'), 'nach dem Prüfen nicht mehr änderbar');
fb_update($U['ann'], $b1, ['product' => 'web', 'title' => 'Seite lädt nicht richtig (neu)', 'body' => 'Beim Öffnen der Kalender-Seite sehe ich nur Weiß – auch in Firefox.', 'app_version' => '']);
t(fb_row($b1)['title'] === 'Seite lädt nicht richtig (neu)' && fb_row($b1)['kind'] === 'bug', 'eigene neue Meldung änderbar, Art bleibt');

// ---------- Screenshot ----------
day_reset($U['dan'], $U['ben'], $U['cat']);
$mkimg = function (string $kind) use ($tmp): string {
    $f = $tmp . '/shot_' . $kind . bin2hex(random_bytes(2));
    if ($kind === 'png') { $im = imagecreatetruecolor(120, 80); imagepng($im, $f); imagedestroy($im); }
    elseif ($kind === 'big') { $im = imagecreatetruecolor(2400, 1200); imagepng($im, $f); imagedestroy($im); }
    elseif ($kind === 'svg') file_put_contents($f, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    elseif ($kind === 'php') file_put_contents($f, "<?php echo 'x';");
    elseif ($kind === 'polyglot') { $im = imagecreatetruecolor(40, 40); ob_start(); imagepng($im); $d = ob_get_clean(); file_put_contents($f, $d . '<?php echo 1; ?>'); }
    return $f;
};
rl_reset();
$sp = $mkimg('png');
$s1 = fb_create($U['dan'], array_merge($good, ['kind' => 'bug', 'title' => 'Mit Screenshot gemeldet']), ['error' => UPLOAD_ERR_OK, 'tmp_name' => $sp, 'name' => 'x.png'], null, true);
$row = fb_row($s1);
t(preg_match('/^[0-9a-f]{24}\.(webp|png)$/', $row['shot']) === 1 && is_file(fb_shot_dir() . '/' . $row['shot']), 'Screenshot gespeichert unter zufälligem Namen');
$img = fb_shot_read($row);
t($img && in_array($img[1], ['image/webp', 'image/png'], true) && @getimagesizefromstring($img[0]) !== false, 'Screenshot wurde neu kodiert (' . ($img[1] ?? '') . ')');
$bigf = $mkimg('big');
$s2 = fb_create($U['dan'], array_merge($good, ['kind' => 'bug', 'title' => 'Großer Screenshot']), ['error' => UPLOAD_ERR_OK, 'tmp_name' => $bigf, 'name' => 'x.png'], null, true);
$bi = getimagesizefromstring(fb_shot_read(fb_row($s2))[0]);
t($bi[0] <= FB_SHOT_MAX_PX && $bi[1] <= FB_SHOT_MAX_PX, 'große Bilder werden auf ' . FB_SHOT_MAX_PX . ' px verkleinert (' . $bi[0] . '×' . $bi[1] . ')');
foreach (['svg' => 'SVG', 'php' => 'PHP-Datei', 'polyglot' => null] as $kind => $label) {
    $bad = $mkimg($kind);
    $before = (int)q1('SELECT COUNT(*) FROM feedback_items');
    $ok = false;
    try { $id = fb_create($U['dan'], array_merge($good, ['title' => 'Schlechter Upload ' . $kind . ' ok']), ['error' => UPLOAD_ERR_OK, 'tmp_name' => $bad, 'name' => 'x.png'], null, true); $ok = $kind === 'polyglot'; if ($ok) { $d = fb_shot_read(fb_row($id)); $ok = !str_contains($d[0], '<?php'); } }
    catch (FbError $e) { $ok = $kind !== 'polyglot'; }
    t($ok, 'Upload ' . ($label ?: 'Bild mit angehängtem PHP') . ': ' . ($kind === 'polyglot' ? 'wird neu kodiert, kein PHP bleibt übrig' : 'abgelehnt'));
    rl_reset();
}
t(throws(fn() => fb_create($U['dan'], array_merge($good, ['title' => 'Upload ohne Tmp-Flag']), ['error' => UPLOAD_ERR_OK, 'tmp_name' => $sp, 'name' => 'x.png']), '/Upload fehlgeschlagen/'), 'Dateien, die nicht per HTTP hochgeladen wurden, werden abgelehnt');
$htaccess = file_get_contents(fb_shot_dir() . '/.htaccess');
t(str_contains($htaccess, 'denied'), 'Screenshot-Ordner per .htaccess gesperrt');
$dir0 = glob(fb_shot_dir() . '/*.{webp,png}', GLOB_BRACE);
fb_delete_own($U['dan'], $s2);
t(fb_row($s2) === null && count(glob(fb_shot_dir() . '/*.{webp,png}', GLOB_BRACE)) === count($dir0) - 1, 'eigene Meldung löschen entfernt auch die Bilddatei');

// ---------- Aufgabe: Screenshots nach 90 Tagen ----------
fb_set_status($s1, 'done', $actor('fb'));
fb_db()->prepare('UPDATE feedback_items SET closed = ? WHERE id = ?')->execute([time() - 95 * 86400, $s1]);
$shotName = fb_row($s1)['shot'];
t(str_contains(fb_task(), '1 alte') && fb_row($s1)['shot'] === '' && !is_file(fb_shot_dir() . '/' . $shotName) && fb_row($s1) !== null, 'Aufgabe löscht alte Screenshots erledigter Meldungen (Meldung bleibt)');

// ---------- Datenschutz: Export + Löschen ----------
$ex = fb_export($U['ann']);
t(count($ex['items']) === 2 && $ex['items'][0]['replies'] !== [] && isset($ex['votes']), 'Export: eigene Meldungen mit Antworten');
$full = me_export(user_load($U['ann']));
t(isset($full['feedback']['items']) && count($full['feedback']['items']) === 2 && !str_contains(json_encode($full), 'password_hash'), 'Datenschutz-Export (me_export) enthält Rückmeldungen');
$pv = me_privacy($U['cat']);
t(($pv['feedback']['items'] ?? 0) >= 5 && ($pv['feedback']['votes'] ?? 0) >= 1, 'Datenschutz-Center zählt Meldungen und Stimmen');
rl_reset();
fb_vote($U['cat'], $i1); // cat hatte schon für i1 gestimmt → zurückgenommen
fb_vote($U['cat'], $i1);   // und wieder gegeben
$before = (int)fb_row($i1)['votes'];
$msg = me_privacy_act($U['cat'], 'feedback_delete', []);
t(fb_count_user($U['cat']) === ['items' => 0, 'votes' => 0] && (int)fb_row($i1)['votes'] === $before - 1 && str_contains($msg, 'gelöscht'), 'Datenschutz-Center „Alle löschen“: Meldungen und Stimmen weg, Zähler stimmen');
$beforeReplies = (int)q1('SELECT COUNT(*) FROM feedback_replies');
fb_reply($i1, 'Zweite Antwort vom Team.', $actor('fb'));
$delUser = $U['fb'];
fb_delete_user($U['ann']);
t(fb_row($i1) === null && fb_row($b1) === null && (int)q1("SELECT COUNT(*) FROM feedback_replies WHERE item_id IN ($i1, $b1)") === 0 && (int)q1("SELECT COUNT(*) FROM feedback_votes WHERE item_id = $i1") === 0, 'Konto-Löschung: Meldungen, Stimmen und Antworten dazu entfernt');
t((int)q1('SELECT COUNT(*) FROM feedback_items WHERE merged_into = ?', [$i1]) === 0 && fb_row($i2) !== null && (int)fb_row($i2)['merged_into'] === 0, 'zusammengeführte Meldungen zeigen nicht mehr auf Gelöschtes');
fb_reply($i2, 'Antwort vom Team', $actor('fb'));
fb_delete_user($U['fb']);
t((int)q1('SELECT COUNT(*) FROM feedback_replies WHERE user_id = ' . $U['fb']) === 0, 'Antworten gelöschter Teamkonten werden anonymisiert');

// ---------- API-Dokumentation ----------
$eps = wad_endpoints();
$webapi = file_get_contents($root . '/inc/modules/webapi.php');
$bad = [];
foreach ($eps as $e) {
    if (!str_contains($webapi, "case '" . $e['m'] . ' ' . $e['p'] . "'")) $bad[] = $e['m'] . ' ' . $e['p'];
    foreach (WAD_FORBIDDEN_PREFIX as $pf) if (str_starts_with($e['p'], $pf)) $bad[] = 'verboten: ' . $e['p'];
    if (!in_array($e['scope'], ['', 'read', 'community', 'presence'], true)) $bad[] = 'Recht ' . $e['scope'];
    if (json_decode($e['res'], true) === null && !str_contains($e['res'], '…')) $bad[] = 'Beispiel kein JSON: ' . $e['p'];
}
t(!$bad && count($eps) >= 14, 'Katalog: jeder Eintrag hat einen echten Endpunkt, kein admin/voice, nur Rechte read/community/presence ' . json_encode($bad));
$defined = [];
preg_match_all("/case '(GET|POST) ([a-z0-9\/_-]+)'/", $webapi, $mm, PREG_SET_ORDER);
foreach ($mm as $x) $defined[] = $x[1] . ' ' . $x[2];
$documented = array_map(fn($e) => $e['m'] . ' ' . $e['p'], $eps);
$undoc = array_values(array_filter(array_diff($defined, $documented), fn($d) => !preg_match('# (admin/|voice/)#', $d)));
t(!$undoc, 'jeder öffentliche Endpunkt ist dokumentiert ' . json_encode($undoc));
$pg = json_encode(wad_playground());
t(!str_contains($pg, 'admin/') && !str_contains($pg, 'voice/') && !preg_match('/gn[ko]_[0-9a-f]{40}/', $pg . json_encode($eps)), 'Spielwiese-Daten: keine internen Endpunkte, keine echten Schlüssel');
t(wad_curl('https://x.test/api.php', 'GET', 'calendar', ['days' => '7', 'x' => ''], null, true) === 'curl -H "Authorization: Bearer $GN_KEY" "https://x.test/api.php?r=calendar&days=7"', 'curl: Schlüssel nur als Umgebungsvariable');
t(str_contains(wad_curl('https://x.test/api.php', 'POST', 'community/post', [], '{"text":"it\'s"}', true), "-d '{\"text\":\"it'\\''s\"}'"), 'curl: Anführungszeichen im Inhalt sicher');

// ---------- HTTP (eingebauter PHP-Server, gleiche Datenbank) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["archiv.php", "feedback.php", "api.php", "me.php", "admin.php"], true)) { http_response_code(404); exit; }'
    . ' $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = [], bool $multipart = false): array {
    global $port;
    if ($post !== null) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $multipart ? $post : http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $U[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    rl_reset();
    // ----- Archiv
    $r = req('/archiv.php');
    t($r['code'] === 200 && str_contains($r['body'], 'class="ar-grid nx-masonry"') && preg_match('/class="ar-card sz-(s|m|l|xl)/', $r['body']) && str_contains($r['body'], 'Super-Uhr') && str_contains($r['body'], 'Beutefilter') && str_contains($r['body'], 'Wartungsfenster'), 'archiv.php: 4er-Raster mit Einträgen aller Produkte');
    t(!str_contains($r['body'], 'Geheimes') && !str_contains($r['body'], 'alles Geheime'), 'archiv.php: Liste ohne 🔞-Details');
    $r = req('/archiv.php?p=d2');
    t(str_contains($r['body'], 'Beutefilter') && !str_contains($r['body'], 'Super-Uhr') && str_contains($r['body'], 'Vorabversion'), 'Filter nach Produkt');
    $r = req('/archiv.php?year=2025');
    t(str_contains($r['body'], 'VRC Nexus 10.0.0') && !str_contains($r['body'], 'Super-Uhr'), 'Filter nach Jahr');
    $r = req('/archiv.php?q=' . urlencode('<script>alert(1)</script>'));
    t(!str_contains($r['body'], '<script>alert(1)</script>') && str_contains($r['body'], 'Nichts gefunden'), 'Suche: Eingabe maskiert');
    $r = req('/archiv.php?p=vrc&v=11.2.0');
    if (getenv('DEBUG')) foreach (['<h1 data-no-i18n>Super-Uhr', '🔞 ***', 'archiv.php?p=vrc&amp;v=11.1.0', 'releases/download/11.2.0/Setup.exe'] as $needle) echo '   ' . (str_contains($r['body'], $needle) ? 'has ' : 'MISSING ') . $needle . "\n";
    t($r['code'] === 200 && str_contains($r['body'], '<h1 data-no-i18n>Super-Uhr') && str_contains($r['body'], '18+ ***') && !str_contains($r['body'], 'Geheimes') && !str_contains($r['body'], 'Unterpunkt') && str_contains($r['body'], 'archiv.php?p=vrc&amp;v=11.1.0')
        && !str_contains($r['body'], 'evil.example') && str_contains($r['body'], 'releases/download/11.2.0/Setup.exe'), 'Dauerlink: Version mit Nachbar, 🔞 nur „***“, nur GitHub-Downloads');
    $r = req('/archiv.php?p=vrc&v=0.0.1');
    t($r['code'] === 404 && str_contains($r['body'], 'nicht gefunden'), 'unbekannter Dauerlink: 404');
    $r = req('/archiv.php?p=web&v=' . $r1['slug']);
    t($r['code'] === 200 && str_contains($r['body'], 'Archiv-Seite') && str_contains($r['body'], '18+ ***') && !str_contains($r['body'], 'Geheimnis'), 'Dauerlink: eigener Webseiten-Eintrag');
    $r = req('/archiv.php?p=news&v=' . rawurlencode('../../etc/passwd'));
    t($r['code'] === 404, 'Dauerlink: Pfad-Tricks → 404');

    // ----- Rückmelde-Center
    rl_reset(); day_reset($U['ben'], $U['dan'], $U['cat']);
    $r = req('/feedback.php');
    t($r['code'] === 200 && str_contains($r['body'], 'class="fb-grid nx-masonry"') && preg_match('/class="fb-card sz-(s|m|l|xl)/', $r['body']) && !str_contains($r['body'], 'Seite lädt nicht'), 'feedback.php: Gäste sehen Ideen im 4er-Raster, keine Fehlermeldungen');
    $r = req('/feedback.php?new=1');
    t($r['code'] === 302 && str_contains($r['head'], 'admin.php?next='), 'Formular ohne Anmeldung → Anmeldung');
    $je = $login('ben');
    $r = req('/feedback.php?new=1', $je);
    t(str_contains($r['body'], 'enctype="multipart/form-data"') && str_contains($r['body'], 'name="shot"') && str_contains($r['body'], 'name="product"'), 'Formular mit Screenshot-Feld');
    $form = ['action' => 'save', 'kind' => 'bug', 'product' => 'android', 'title' => 'HTTP-Fehler <script>x</script>', 'body' => 'Beschreibung über das Formular, lang genug für die Prüfung.', 'app_version' => '11.2.0'];
    $cnt = fn() => (int)q1('SELECT COUNT(*) FROM feedback_items');
    $before = $cnt();
    $r = req('/feedback.php', '', $form, $same);
    t($r['code'] !== 200 && $cnt() === $before, 'ohne Anmeldung: keine Meldung');
    $r = req('/feedback.php', $je, $form, ['Origin: https://boese.example']);
    t($r['code'] === 403 && $cnt() === $before, 'fremde Herkunft: 403 (kein Anlegen)');
    $r = req('/feedback.php', $je, $form, $same);
    preg_match('/Location: feedback\.php\?id=(\d+)/', $r['head'], $mm); $hid = (int)($mm[1] ?? 0);
    t($r['code'] === 302 && $hid > 0 && $cnt() === $before + 1, 'angemeldet: Meldung angelegt ' . ($cnt() - $before) . ' ' . $hid);
    $r = req('/feedback.php?id=' . $hid, $je);
    t(str_contains($r['body'], 'HTTP-Fehler &lt;script&gt;') && !str_contains($r['body'], 'HTTP-Fehler <script>') && str_contains($r['body'], 'deine Meldung ist angekommen') && str_contains($r['body'], 'Löschen'), 'Ansicht maskiert, Rückmeldung nach dem Senden, Eigentümer:in darf löschen');
    $r = req('/feedback.php?id=' . $hid);
    t($r['code'] === 404, 'Gast sieht Fehlermeldung nicht (404)');
    $r = req('/feedback.php?id=' . $hid, $login('cat'));
    t($r['code'] === 404, 'andere Person sieht Fehlermeldung nicht (404)');
    // Upload per HTTP
    $png = $mkimg('png');
    $r = req('/feedback.php', $je, array_merge($form, ['title' => 'Mit Bild über HTTP', 'shot' => new CURLFile($png, 'image/png', 'shot.png')]), $same, true);
    preg_match('/Location: feedback\.php\?id=(\d+)/', $r['head'], $mm); $sid = (int)($mm[1] ?? 0);
    t($sid > 0 && fb_row($sid)['shot'] !== '', 'Upload über das Formular gespeichert');
    if (getenv('DEBUG')) { $rr = req('/feedback.php?new=1', $je); preg_match('/role="alert">(.*?)<\/div>/s', $rr['body'], $mx); echo '   flash: ' . ($mx[1] ?? '-') . "\n"; }
    $r = req('/feedback.php?shot=' . $sid, $je);
    t($r['code'] === 200 && str_contains($r['head'], 'nosniff') && preg_match('#Content-Type: image/(webp|png)#i', $r['head']) && str_contains($r['head'], 'sandbox') && @getimagesizefromstring($r['body']) !== false, 'Screenshot: nur Bild-Typ, nosniff, sandbox, Eigentümer:in');
    $r = req('/feedback.php?shot=' . $sid);
    t($r['code'] === 404, 'Screenshot für Gäste: 404');
    $r = req('/feedback.php?shot=' . $sid, $login('cat'));
    t($r['code'] === 404, 'Screenshot für andere Personen: 404');
    $r = req('/feedback.php?shot=' . $sid, $login('fb'));
    t($r['code'] === 200, 'Screenshot für das Team: sichtbar');
    $r = req('/feedback.php?shot=../../etc/passwd', $je);
    t($r['code'] === 404, 'Screenshot: Pfad-Tricks → 404');
    $fake = $tmp . '/fake.png'; file_put_contents($fake, '<?php system("id"); ?>');
    $before = $cnt();
    $r = req('/feedback.php', $je, array_merge($form, ['title' => 'Falsches Bild per HTTP', 'shot' => new CURLFile($fake, 'image/png', 'shot.png')]), $same, true);
    t($cnt() === $before && str_contains($r['head'], 'Location: feedback.php?new=1'), 'Datei, die kein Bild ist, wird abgelehnt (kein Eintrag)');
    // Abstimmen über HTTP
    $idea = fb_create($U['cat'], array_merge($good, ['title' => 'Idee für die HTTP-Abstimmung']));
    $r = req('/feedback.php', $je, ['action' => 'vote', 'id' => $idea], ['Origin: https://boese.example']);
    t($r['code'] === 403 && (int)fb_row($idea)['votes'] === 0, 'Abstimmen von fremder Seite: 403');
    $r = req('/feedback.php', $je, ['action' => 'vote', 'id' => $idea], $same);
    t($r['code'] === 302 && (int)fb_row($idea)['votes'] === 1, 'Abstimmen angemeldet');
    $r = req('/feedback.php?id=' . $idea);
    t(str_contains($r['body'], '▲ <b>1</b> Stimme') && str_contains($r['body'], 'Anmelden'), 'Gast sieht Stimmen, aber keinen Knopf');
    $r = req('/feedback.php?id=' . $idea, $je);
    t(str_contains($r['body'], 'aria-pressed="true"') && str_contains($r['body'], 'Stimme zurücknehmen'), 'Abstimmen-Knopf zeigt den eigenen Stand (aria-pressed)');
    // Datenschutz-Center
    $r = req('/me.php?tab=privacy', $je);
    t(str_contains($r['body'], 'Rückmeldungen') && str_contains($r['body'], 'feedback_delete'), 'Datenschutz-Center zeigt Rückmeldungen mit Löschknopf');
    $r = req('/me.php', $je, ['tab' => 'privacy', 'action' => 'priv', 'do' => 'feedback_delete'], ['Origin: https://boese.example']);
    t($r['code'] === 403 && fb_count_user($U['ben'])['items'] > 0, 'Löschen von fremder Seite: 403');
    // Admin
    $jb = $login('dan');
    $r = req('/admin.php', $jb, ['tab' => 'feedback', 'action' => 'fb_status', 'id' => $hid, 'status' => 'planned'], $same);
    t($r['code'] === 403 && fb_row($hid)['status'] === 'new', 'Admin: Status ohne Recht → 403');
    $jf = $login('fb');
    $r = req('/admin.php?tab=feedback', $jf);
    t($r['code'] === 200 && str_contains($r['body'], 'Warteschlange') && str_contains($r['body'], 'HTTP-Fehler &lt;script&gt;'), 'Admin → Rückmeldungen mit Recht feedback.manage');
    $r = req('/admin.php?tab=feedback&id=' . $hid, $jf);
    t(str_contains($r['body'], 'name="target"') && str_contains($r['body'], 'name="text"') && str_contains($r['body'], 'Zusammenführen'), 'Admin: Meldung mit Antwort-, Status- und Zusammenführen-Formular');
    $r = req('/admin.php', $jf, ['tab' => 'feedback', 'action' => 'fb_reply', 'id' => $hid, 'text' => 'Wir schauen es uns an.', 'status' => 'checked'], $same);
    t($r['code'] === 302 && fb_row($hid)['status'] === 'checked', 'Admin: Antwort + Status gesetzt');
    $r = req('/feedback.php?id=' . $hid, $je);
    t(str_contains($r['body'], 'Wir schauen es uns an.') && str_contains($r['body'], 'GhostNode-Team'), 'Eigentümer:in sieht die Antwort des Teams');
    $r = req('/admin.php?tab=feedback', $login('ar'));
    t(!str_contains($r['body'], 'Warteschlange'), 'Admin → Rückmeldungen nicht ohne feedback.manage');
    $r = req('/admin.php?tab=archive', $login('ar'));
    t($r['code'] === 200 && str_contains($r['body'], 'name="body"') && str_contains($r['body'], 'Dauerlink'), 'Admin → Archiv mit Recht archive.manage');
    $r = req('/admin.php?tab=archive', $jf);
    t(!str_contains($r['body'], 'name="published"'), 'Admin → Archiv nicht ohne archive.manage');
    $r = req('/admin.php', $jf, ['tab' => 'archive', 'action' => 'ar_save', 'product' => 'web', 'title' => 'Unerlaubter Eintrag', 'body' => 'Sollte nicht gehen, weil das Recht fehlt.', 'date' => '2026-11-29'], $same);
    t($r['code'] === 403, 'Archiv-Eintrag ohne Recht → 403');
    $r = req('/admin.php', $login('ar'), ['tab' => 'archive', 'action' => 'ar_save', 'product' => 'news', 'title' => 'Ankündigung per Admin', 'body' => "Hallo zusammen!\n- 🔞 Detail", 'date' => '2026-11-29', 'published' => '1'], $same);
    t($r['code'] === 302 && (int)q1("SELECT COUNT(*) FROM archive_notes WHERE title = 'Ankündigung per Admin'") === 1, 'Archiv-Eintrag mit Recht angelegt');
    $r = req('/archiv.php?p=news');
    t(str_contains($r['body'], 'Ankündigung per Admin') && str_contains($r['body'], 'Hallo zusammen') && !str_contains($r['body'], '🔞 Detail'), 'neuer Eintrag im Archiv, 🔞-Detail nicht');

    // ----- API-Dokumentation und Spielwiese
    $r = req('/api.php');
    t($r['code'] === 200 && str_contains($r['body'], 'id="playground"') && str_contains($r['body'], 'id="pgSend"') && str_contains($r['body'], 'id="wa-data"') && str_contains($r['body'], 'class="ap-pg nx-masonry"'), 'api.php: Spielwiese und Daten vorhanden');
    t(substr_count($r['body'], 'ap-det') >= count($eps) && str_contains($r['body'], 'id="ep-community-post"') && str_contains($r['body'], 'Beispielantwort'), 'api.php: jeder Endpunkt mit Parametern und Beispielantwort');
    t(!str_contains($r['body'], 'admin/overview') && !str_contains($r['body'], 'voice/sync') && !str_contains($r['body'], 'voice/token'), 'api.php: keine internen Endpunkte');
    preg_match('#<script type="application/json" id="wa-data">(.*?)</script>#s', $r['body'], $mm);
    $wd = json_decode($mm[1] ?? '', true);
    t(is_array($wd) && $wd['path'] === '/api.php' && count($wd['eps']) === count($eps), 'Spielwiese: Daten als JSON, Pfad der echten API');
    $r = req('/api.php?r=status');
    $j = json_decode($r['body'], true);
    t($r['code'] === 200 && ($j['ok'] ?? false) === true && str_contains($r['head'], 'application/json'), 'echte API antwortet (Ziel der Spielwiese)');
    $r = req('/api.php?r=me');
    t($r['code'] === 401, 'echte API: Endpunkt mit Recht ohne Schlüssel → 401');
} finally {
    proc_terminate($proc);
    if (getenv('KEEP_TMP')) echo "tmp: $tmp\n"; else { @set_setting('community_wordfilter', ''); rmrf($tmp); }
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
