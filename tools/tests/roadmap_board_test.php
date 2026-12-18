<?php
/**
 * Tests für das Roadmap-Board (Roadmap.php, inc/modules/roadmapboard.php) – nur Testdaten:
 *  - rm_topic_label(): Versionsnummern nur in der Anzeige entfernen
 *  - „Verfolgt“ (rm_followed): nur öffentliche Ideen mit Stimme eines Team-Mitglieds; nie Fehler, zurückgehaltene, zusammengeführte, erledigte, abgelehnte, 18+
 *  - gerenderte Seite: vier Spalten, keine Versionsnummern in den Themen, 18+-Punkte für Gäste und Konten ohne Verified 18+ nur als „🔞 ***“
 *  - Versionen aus dem Changelog-Zwischenspeicher (kein Netzwerk), 18+-Zeilen maskiert
 *   php tools/tests/roadmap_board_test.php                   (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/roadmap_board_test.php   (MySQL/MariaDB)
 */
require __DIR__ . '/_w94b.php';
require $root . '/inc/modules/roadmapboard.php';
require_once $root . '/inc/modules/feedback.php';
fb_schema(); rv_schema();

// ---------- Themenname ohne Version ----------
$cases = [
    '5.3 – Android 2.0' => 'Android 2.0',
    '5.0 – Plattform & Plugin-Marktplatz' => 'Plattform & Plugin-Marktplatz',
    'Bereits erschienen: 5.0 – 5.2' => 'Bereits erschienen',
    '6.0 – „Verbunden“: Plattform, Baukasten & Anfragen' => '„Verbunden“: Plattform, Baukasten & Anfragen',
    '9.10 – Als Nächstes' => 'Als Nächstes',
    '9.9: Neu' => 'Neu',
    'Phase 2 – Konto & Profile' => 'Konto & Profile',
    '5.8 – 🔞 NSFW 2.0' => '🔞 NSFW 2.0',
    'v8.1 – 8.5 - Geräte' => 'Geräte',
    'Nexus Core & Stabilität' => 'Nexus Core & Stabilität',
    'Android 2.0' => 'Android 2.0',
    '5.x – Plan' => 'Plan',
    '9.9' => '9.9',
];
foreach ($cases as $in => $want) t(rm_topic_label($in) === $want, 'Themenname „' . $in . '“ → „' . $want . '“ (' . rm_topic_label($in) . ')');

// ---------- Verfolgt ----------
$rPlain = $mkrole([]); $rTeam = $mkrole(['feedback.manage']); $rEd = $mkrole(['roadmap.edit']);
$U = ['author' => $mkuser('author', $rPlain), 'fan' => $mkuser('fan', $rPlain), 'team' => $mkuser('team', $rTeam), 'team2' => $mkuser('team2', $rTeam),
    'gone' => $mkuser('gone', $rTeam), 'ed' => $mkuser('ed', $rEd), 'v18' => $mkuser('vee', $rPlain)];
t(rm_followed() === [], 'ohne Ideen: leere Liste (' . $engine . ')');
$seq = 0;
$mk = function (string $kind, string $title, array $set = []) use ($U, $db, &$seq): int {
    rl_reset();
    $id = fb_create($U['author'], ['kind' => $kind, 'product' => 'vrc', 'title' => $title, 'body' => 'Ausführliche Beschreibung für den Test dieser Meldung.'], null, time() - 90000 * (30 - ++$seq));   // je Meldung ein eigener Tag (Tageslimit)
    foreach (($set + ['hold' => 0]) as $col => $val) $db->prepare('UPDATE feedback_items SET ' . $col . ' = ? WHERE id = ?')->execute([$val, $id]);
    return $id;
};
$vote = function (int $uid, int $id) use ($db): void { $db->prepare('INSERT INTO feedback_votes (item_id, user_id, created) VALUES (?, ?, ?)')->execute([$id, $uid, time()]); fb_votes_recount($id); };
$iOk = $mk('idea', 'Idee mit Team-Stimme Alpha');
$iOk2 = $mk('idea', 'Idee mit Team-Stimme Beta');
$iFan = $mk('idea', 'Idee nur mit Community-Stimme');
$iNone = $mk('idea', 'Idee ganz ohne Stimmen');
$iGone = $mk('idea', 'Idee mit Stimme eines gesperrten Teamkontos');
$bBug = $mk('bug', 'Fehler mit Team-Stimme Gamma');
$iHold = $mk('idea', 'Zurückgehaltene Idee Delta', ['hold' => 1]);
$iHide = $mk('idea', 'Ausgeblendete Idee Epsilon', ['hold' => 2]);
$iMerged = $mk('idea', 'Zusammengeführte Idee Zeta', ['merged_into' => $iOk]);
$iDone = $mk('idea', 'Erledigte Idee Eta', ['status' => 'done']);
$iRej = $mk('idea', 'Abgelehnte Idee Theta', ['status' => 'rejected']);
$iAdult = $mk('idea', 'Szenen-Vorlagen mit Grenzen Iota');
$iPlanned = $mk('idea', 'Geplante Idee Kappa', ['status' => 'planned']);
t(rm_followed() === [], 'ohne Team-Stimme: nichts verfolgt');
foreach ([$iOk, $iOk2, $bBug, $iHold, $iHide, $iMerged, $iDone, $iRej, $iAdult, $iPlanned] as $id) $vote($U['team'], $id);
$vote($U['team2'], $iOk); $vote($U['fan'], $iOk); $vote($U['fan'], $iFan);
$vote($U['gone'], $iGone); $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['gone']]);
$fol = rm_followed(); $fids = array_column($fol, 'id');
$want = [$iOk, $iOk2, $iPlanned]; sort($want); $got = $fids; sort($got);
t($got === $want, 'Verfolgt: genau die öffentlichen Ideen mit Team-Stimme (' . implode(',', $fids) . ')');
t(!in_array($bBug, $fids, true), 'Fehlermeldung mit Team-Stimme: nie verfolgt');
t(!array_intersect([$iHold, $iHide], $fids), 'zurückgehaltene/ausgeblendete Idee: nie verfolgt');
t(!in_array($iMerged, $fids, true) && !in_array($iDone, $fids, true) && !in_array($iRej, $fids, true), 'zusammengeführt/erledigt/abgelehnt: nicht verfolgt');
t(!in_array($iAdult, $fids, true), 'Idee mit 18+-Wörtern im Titel: nie auf der öffentlichen Seite');
t(!in_array($iFan, $fids, true) && !in_array($iNone, $fids, true) && !in_array($iGone, $fids, true), 'Community-Stimme, keine Stimme, Stimme eines inaktiven Teamkontos: nicht verfolgt');
t($fids[0] === $iOk && $fol[0]['votes'] === 3 && $fol[0]['product_label'] === FB_PRODUCTS['vrc'] && $fol[0]['title'] === 'Idee mit Team-Stimme Alpha', 'meiste Stimmen zuerst, Titel, Produkt, Stimmenzahl (alle Konten)');
t(!array_key_exists('user_id', $fol[0]) && !array_key_exists('author', $fol[0]), 'keine Angaben zur meldenden Person');
t(count(rm_followed(2)) === 2, 'Grenze der Liste');
$db->exec('ALTER TABLE feedback_votes RENAME TO feedback_votes_x');
t(rm_followed() === [], 'Tabellen fehlen: leere Liste, kein Fehler');
$db->exec('ALTER TABLE feedback_votes_x RENAME TO feedback_votes');
t(count(rm_followed()) === 3, 'Tabellen wieder da: Liste zurück');

// ---------- Versionen aus dem Zwischenspeicher ----------
@mkdir(DATA_DIR . '/cache', 0700, true);
t(rm_releases_cached() === [] || true, 'ohne Zwischenspeicher: kein Absturz');
$rel = [
    ['v' => '9.9.5', 'date' => '2026-12-10T10:00:00Z', 'body' => "## VRC Nexus 9.9.5\n### New in 9.9.5 – Freundes-Karte\n- Freundes-Karte: Darstellungsfehler behoben\n", 'url' => '', 'assets' => [], 'pre' => false],
    ['v' => '9.9.6', 'date' => '2026-12-12T10:00:00Z', 'body' => "## VRC Nexus 9.9.6\n### New in 9.9.6 – Menüs in Abschnitten\n- Community-Menü neu gegliedert\n  - Unterpunkt bleibt weg\n- Boob-Funktion: geheime Einzelheit\n- Gemeinsames Safeword für Gruppen\n- Zweiter normaler Punkt\n\n| File | Size |\n|---|---|\n| setup.exe | 1 |\n- Nach der Tabelle\n", 'url' => '', 'assets' => [], 'pre' => false],
];
file_put_contents(DATA_DIR . '/cache/changelog_releases.json', json_encode($rel, JSON_UNESCAPED_UNICODE));
$rc = rm_releases_cached();
t(array_column($rc, 'v') === ['9.9.6', '9.9.5'], 'Versionen aus dem Zwischenspeicher, neueste zuerst');
[$ht, $hh] = rm_release_highlights($rel[1]['body']);
t($ht === 'Menüs in Abschnitten' && str_contains($hh, 'Community-Menü neu gegliedert') && str_contains($hh, 'Zweiter normaler Punkt'), 'Kurzfassung: Titel und Punkte');
t(!str_contains($hh, 'Unterpunkt') && !str_contains($hh, 'Nach der Tabelle') && !str_contains($hh, 'setup.exe'), 'Kurzfassung: nur erste Ebene, ohne Download-Tabelle');
t(!str_contains($hh, 'Boob') && !str_contains($hh, 'Safeword') && substr_count($hh, '🔞 ***') === 1, 'Kurzfassung: 18+-Zeilen als einzelne „🔞 ***“');

// ---------- Seite (HTTP) ----------
w94b_server(['Roadmap.php', 'admin.php', 'feedback.php']);
$g = req('/Roadmap.php'); $body = $g['body'];
t($g['code'] === 200 && str_contains($body, '</html>'), 'Seite lädt als Gast (HTTP 200)');
preg_match_all('/<h2 class="rm-colh"[^>]*>([^<]*)</', $body, $m);
t(array_map('trim', $m[1]) === ['👀 Verfolgt', '🗺️ Planung', '🛠 In Arbeit', '✅ Fertig'], 'vier Spalten in der Reihenfolge Verfolgt – Planung – In Arbeit – Fertig');
t(substr_count($body, 'class="rm-col ') === 4 && substr_count($body, 'sz-s') >= 4 && str_contains($body, 'rm-board nx-masonry'), 'Spalten sind Kacheln S im Mauerwerk-Raster');
$cols = preg_split('/<section class="rm-col /', $body); array_shift($cols);   // [Verfolgt, Planung, In Arbeit, Fertig, …]
$cF = $cols[0] ?? ''; $cP = $cols[1] ?? ''; $cW = $cols[2] ?? ''; $cD = $cols[3] ?? '';
t(str_contains($cF, 'Idee mit Team-Stimme Alpha') && str_contains($cF, 'href="feedback.php?id=' . $iOk . '"') && str_contains($cF, 'Idee mit Team-Stimme Beta') && str_contains($cF, 'Geplante Idee Kappa'), 'Verfolgt zeigt die Ideen mit Team-Stimme samt Link');
$bad = true; foreach (['Fehler mit Team-Stimme', 'Zurückgehaltene', 'Ausgeblendete', 'Zusammengeführte', 'Erledigte Idee', 'Abgelehnte', 'nur mit Community-Stimme', 'ganz ohne Stimmen', 'gesperrten Teamkonto', 'Szenen-Vorlagen mit Grenzen'] as $x) if (str_contains($body, $x)) $bad = false;
t($bad, 'Verfolgt: nichts von Fehlern, Zurückgehaltenem, Zusammengeführtem, Erledigtem, 18+ oder ohne Team-Stimme im HTML');
t(!str_contains($body, 'Ideen im Feedback mit ▲ markieren'), 'Hinweis für das Team nicht für Gäste');
preg_match_all('/<details class="rm-topic"[^>]*><summary><span class="ic"[^>]*>[^<]*<\/span><b>([^<]*)<\/b>/u', $body, $m);
$labels = $m[1];
t(count($labels) > 20 && !array_filter($labels, fn($l) => preg_match('/^(v\s*)?\d+\.\d/u', $l) || preg_match('/\d+\.\d+ – /u', $l)), 'keine Versionsnummern in den Themen-Überschriften (' . count($labels) . ' Themen)');
t(in_array('Android 2.0', $labels, true) && in_array('Aktuelle Releases der Desktop-App', $labels, true) && in_array('Als Nächstes', $labels, true) && in_array('Bereits erschienen', $labels, true) && !str_contains($body, 'Bereits erschienen: 5.0'), 'Themen ohne Version: Android 2.0, Aktuelle Releases …, Als Nächstes, Bereits erschienen');
foreach (['Mastodon 5.0.1 im GhostNode-Fork', 'VR-Overlay: Bilder direkt über die Grafikkarte (weniger CPU)', 'GhostGames: Spieledatenbank, News, Gratis-Spiele', 'GhostGames: interaktive Spielkarten'] as $x) t(str_contains($cP, e($x)) && !str_contains($cW . $cD, e($x)), 'Planung: ' . $x);
t(str_contains($cW, e('Welt-Admin-Panel mit Aktions-Ketten (Unity)')) && !str_contains($cP . $cD, e('Welt-Admin-Panel mit Aktions-Ketten (Unity)')), 'In Arbeit: Welt-Admin-Panel mit Aktions-Ketten (Unity)');
foreach (['VRChat-Kalender und Live-Verbindung zu VRChat', 'Instanz-Optionen, Welt-Bewertungen, Gruppen-Galerien und Audit-Log', 'Profil: Abzeichen, Tag-Chips und animierter Dekorations-Rahmen', 'Manueller Boop an Freunde', 'Neue Anmeldeseite mit QR-Login und gespeicherten Konten', 'Danksagung an VRCX in den Credits', 'Freundes-Karte: Darstellungsfehler behoben', 'Community- und Game-&-OSC-Menü in Abschnitten gegliedert'] as $x) t(str_contains($cD, e($x)), 'Fertig: ' . $x);
t(!str_contains($cD, '<details class="rm-topic" open') && substr_count($cD, '<details class="rm-topic"') > 10 && str_contains($cP, '<details class="rm-topic" open'), 'Fertig: Themen eingeklappt mit Anzahl, Planung offen');
t(str_contains($body, 'class="rm-vb"') && str_contains($cP, 'zum Abstimmen anmelden') && !str_contains($body, 'name="rm_act"'), 'Gast: Stimmen-Anzeige mit Anmelde-Link in der Planung, keine Formulare');

// 18+: für Gäste und Konten ohne Verified 18+ nie Klartext – geprüft an allen Punkten der Datenfelder in Roadmap.php
$src = (string)file_get_contents($root . '/Roadmap.php');
$region = '';
foreach ([['$plan5 = [', '$plan5_always'], ['$modules = [', '$open34'], ['$planWeb = [', '// Fest für die Zukunft']] as [$a, $b]) { $i = strpos($src, $a); $j = strpos($src, $b, (int)$i); $region .= substr($src, (int)$i, (int)$j - (int)$i) . "\n"; }
preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/u", $region, $mm);
$adultTxt = [];
foreach (array_unique($mm[1]) as $s) { $s = str_replace("\\'", "'", $s); if (mb_strlen($s) >= 12 && rm_adult('', $s)) $adultTxt[] = $s; }
t(count($adultTxt) > 30, '18+-Punkte in den Daten gefunden (' . count($adultTxt) . ')');
$leaks = fn(string $html) => array_values(array_filter($adultTxt, fn($s) => str_contains($html, e($s)) || str_contains($html, $s)));
t(!$leaks($body), 'Gast: kein 18+-Punkt im Klartext' . ($leaks($body) ? ' – ' . implode(' | ', array_slice($leaks($body), 0, 3)) : ''));
t(str_contains($body, '🔞 ***') && !str_contains($body, 'NSFW'), 'Gast: nur „🔞 ***“, auch die Themen-Überschriften der 18+-Bereiche sind maskiert');
$jFan = w94b_login($U['fan']); $pf = req('/Roadmap.php', $jFan);
t($pf['code'] === 200 && !$leaks($pf['body']) && !str_contains($pf['body'], 'NSFW'), 'angemeldet ohne Verified 18+: kein 18+-Klartext');
t(!str_contains($pf['body'], 'Ideen im Feedback mit ▲ markieren'), 'Hinweis für das Team nicht für normale Konten');
$jTeam = w94b_login($U['team']); $pt = req('/Roadmap.php', $jTeam);
t(str_contains($pt['body'], 'Ideen im Feedback mit ▲ markieren damit') || str_contains($pt['body'], 'Ideen im Feedback mit ▲ markieren, damit sie hier erscheinen.'), 'Team-Mitglied sieht den Hinweis zum Markieren');

// Abstimmen in der Planung funktioniert weiter (gleicher Weg, CSRF)
$pcol = preg_split('/<section class="rm-col /', $pf['body']); array_shift($pcol);
preg_match_all('/<form method="POST" action="Roadmap.php" class="rm-vf">(?:<input type="hidden" name="_csrf"[^>]*>)?<input type="hidden" name="rm_act" value="vote"><input type="hidden" name="key" value="([0-9a-f]{16})"/', $pcol[1] ?? '', $mv);
t(count($mv[1]) > 20 && str_contains($pcol[1] ?? '', 'name="_csrf"'), 'angemeldet: Stimmen-Formulare in der Planung (' . count($mv[1]) . ')');
rl_reset();
$key = $mv[1][0];
$r = req('/Roadmap.php', $jFan, ['rm_act' => 'vote', 'key' => $key]);
t($r['code'] === 302 && (int)q1('SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ?', [$key]) === 1, 'Stimme in der Planung gesetzt');
$r = req('/Roadmap.php', $jFan, ['rm_act' => 'vote', 'key' => $key]);
t((int)q1('SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ?', [$key]) === 0, 'zweiter Klick nimmt sie zurück');
$r = req('/Roadmap.php', $jFan, ['rm_act' => 'vote', 'key' => $key], ['X-CSRF-Token: falsch']);
t($r['code'] === 403 && (int)q1('SELECT COUNT(*) FROM roadmap_votes') === 0, 'falsches CSRF-Token → 403');

// Bearbeitungsmodus: Status-Schalter je Punkt
$jEd = w94b_login($U['ed']); $pe = req('/Roadmap.php?edit=1', $jEd);
t(str_contains($pe['body'], 'Bearbeitungsmodus') && substr_count($pe['body'], 'class="rm-st rm-st-') > 100 && str_contains($pe['body'], 'data-k="'), 'Bearbeitungsmodus: Status-Schalter an den Punkten');
t(!str_contains(req('/Roadmap.php?edit=1', $jFan)['body'], 'Bearbeitungsmodus'), 'Bearbeitungsmodus nur mit Recht roadmap.edit');

// Versionen
t(str_contains($body, 'data-pane="versions"') && str_contains($body, '9.9.6') && str_contains($body, 'Menüs in Abschnitten') && str_contains($body, 'Community-Menü neu gegliedert') && str_contains($body, 'changelog.php#v9.9.6'), 'Versionen: Übersicht aus dem Zwischenspeicher mit Inhalt und Link');
t(strpos($body, 'id="ver9.9.6"') < strpos($body, 'id="ver9.9.5"') && !str_contains($body, 'geheime Einzelheit') && !str_contains($body, 'Gemeinsames Safeword für Gruppen</li>'), 'Versionen: neueste zuerst, 18+-Zeilen nur als „🔞 ***“');
unlink(DATA_DIR . '/cache/changelog_releases.json');
t(str_contains(req('/Roadmap.php')['body'], 'changelog.php') && req('/Roadmap.php')['code'] === 200, 'ohne Versionsdaten: Hinweis mit Link zum Changelog, Seite lädt');

// Verified 18+: Klartext, Seite nie zwischengespeichert
require_once $root . '/inc/modules/vrchat.php'; require_once $root . '/inc/modules/nexusacct.php';
$vB = 'usr_' . substr(md5('rb' . microtime()), 0, 8) . '-1111-2222-3333-444444444444';
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$U['v18']]);
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$U['v18'], $vB, 'BenVR', '', time()]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vB, 'BenVR', time(), time(), time(), time() + 86400]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vB]);
$j18 = w94b_login($U['v18']); $p18 = req('/Roadmap.php', $j18);
t(str_contains($p18['body'], e('Gemeinsames Safeword für Gruppen')) && stripos($p18['head'], 'no-store') !== false && !str_contains($p18['body'], 'name="key" value="' . substr(sha1('5x|5.8 – 🔞 NSFW 2.0|Erweiterungen für Spielzeug, Szenen und Avatar-Systeme'), 0, 16)), 'Verified 18+: Klartext sichtbar, nicht abstimmbar, Seite nicht zwischengespeichert');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vB]);
t(!$leaks(req('/Roadmap.php', $j18)['body']), 'NSFW-Schalter aus → wieder maskiert');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vB]);
set_setting('discord_nsfw_off', '1');
t(!$leaks(req('/Roadmap.php', $j18)['body']), 'Panik → für alle maskiert');
set_setting('discord_nsfw_off', '');

$log = (string)@file_get_contents($tmp . '/srv.log');
t(!preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)/', $log), 'keine PHP-Warnungen oder -Fehler beim Rendern' . (preg_match('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)[^\n]*/', $log, $lm) ? ': ' . $lm[0] : ''));
w94b_done();
