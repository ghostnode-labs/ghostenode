<?php
/**
 * Tests für die Roadmap-Abstimmung (Roadmap.php, inc/modules/roadmapvote.php): eine Stimme je Konto und Punkt, zurücknehmbar, Ratenbegrenzung,
 * Sperre je Punkt, Sortierung nach Stimmen, 18+-Punkte nur als „🔞 ***“ und nicht abstimmbar, CSRF – nur Testdaten.
 *   php tools/tests/roadvote94_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/roadvote94_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen, siehe README)
 */
require __DIR__ . '/_w94b.php';
require $root . '/inc/modules/roadmapvote.php';
rv_schema();

t(isset(PERMISSIONS['roadmap.edit']), 'Recht roadmap.edit vorhanden (' . $engine . ')');
$tabs = db_tables($db);
t(in_array('roadmap_votes', $tabs, true) && in_array('roadmap_locks', $tabs, true) && in_array('roadmap_vote_log', $tabs, true), 'Tabellen angelegt (Migration)');
$rPlain = $mkrole([]); $rEd = $mkrole(['roadmap.edit']);
$U = ['a' => $mkuser('a', $rPlain), 'b' => $mkuser('b', $rPlain), 'c' => $mkuser('c', $rPlain), 'ed' => $mkuser('ed', $rEd)];
$K1 = '00000000000000a1'; $K2 = '00000000000000a2'; $KD = '00000000000000d0'; $KA = '00000000000000ad';
$votable = [$K1 => true, $K2 => true]; $adult = [$KA => true];

// ---------- 18+-Erkennung ----------
t(rm_adult('5.8 – 🔞 NSFW 2.0', 'Irgendwas') && rm_adult('x', '🔞 NSFW-Ausbau') && rm_adult('x', 'Gemeinsames Safeword für Gruppen') && rm_adult('x', '18+-Events mit Altersprüfung') && rm_adult('x', 'Szenen-Vorlagen mit Zeitplan'), '18+-Punkte werden erkannt');
t(!rm_adult('x', 'OSC-Szenen: mehrere Parameter, Chatbox und Licht in einem Knopf') && !rm_adult('5.6 – Creator & OSC', 'Poster-Verwaltung direkt in der App') && !rm_adult('x', 'Plugin-Marktplatz in der App'), 'normale Punkte nicht');

// ---------- Abstimmen ----------
t(throws(fn() => rv_toggle(0, $K1, $votable), '/anmelden/') && throws(fn() => rv_toggle(999999, $K1, $votable), '/anmelden/'), 'ohne Konto keine Stimme');
[$on, $n] = rv_toggle($U['a'], $K1, $votable);
t($on === true && $n === 1 && rv_counts()[$K1] === 1 && isset(rv_mine($U['a'])[$K1]) && !isset(rv_mine($U['b'])[$K1]), 'Stimme gesetzt, nur für das eigene Konto');
[$on, $n] = rv_toggle($U['a'], $K1, $votable);
t($on === false && $n === 0 && !isset(rv_counts()[$K1]), 'zweiter Klick nimmt die Stimme zurück (eine Stimme je Konto)');
rv_toggle($U['a'], $K1, $votable); rv_toggle($U['b'], $K1, $votable); [, $n] = rv_toggle($U['c'], $K1, $votable);
t($n === 3 && (int)q1('SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ?', [$K1]) === 3, 'drei Konten, drei Stimmen');
$db->prepare('INSERT OR IGNORE INTO roadmap_votes (item_key, user_id, created) VALUES (?, ?, ?)')->execute([$K1, $U['a'], time()]);
t((int)q1('SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ? AND user_id = ?', [$K1, $U['a']]) === 1, 'Datenbank erlaubt keine Doppel-Stimme');
t(throws(fn() => rv_toggle($U['a'], 'xyz', $votable), '/nicht/') && throws(fn() => rv_toggle($U['a'], str_repeat('G', 16), $votable), '/nicht/'), 'ungültiger Schlüssel');
t(throws(fn() => rv_toggle($U['a'], $KD, $votable), '/nicht \(mehr\)/'), 'erledigter/unbekannter Punkt: keine neue Stimme');
t(throws(fn() => rv_toggle($U['a'], $KA, $votable, $adult), '/nicht/') && !isset(rv_counts()[$KA]), '18+-Punkt: nicht abstimmbar');
// erledigt geworden: Stimme bleibt, Zurücknehmen geht
$db->prepare('INSERT INTO roadmap_votes (item_key, user_id, created) VALUES (?, ?, ?)')->execute([$KD, $U['a'], time()]);
[$on, ] = rv_toggle($U['a'], $KD, $votable);
t($on === false && !isset(rv_counts()[$KD]), 'Stimme bei erledigtem Punkt lässt sich zurücknehmen');

// ---------- Sperre ----------
rv_set_lock($K2, true, $U['ed']);
t(isset(rv_locks()[$K2]) && throws(fn() => rv_toggle($U['a'], $K2, $votable), '/gesperrt/'), 'gesperrt: keine neue Stimme');
$db->prepare('INSERT INTO roadmap_votes (item_key, user_id, created) VALUES (?, ?, ?)')->execute([$K2, $U['b'], time()]);
[$on, ] = rv_toggle($U['b'], $K2, $votable);
t($on === false, 'gesperrt: Zurücknehmen geht weiter');
rv_set_lock($K2, false, $U['ed']);
[$on, ] = rv_toggle($U['a'], $K2, $votable);
t($on === true && !isset(rv_locks()[$K2]), 'wieder geöffnet: Stimme möglich');
t(throws(fn() => rv_set_lock('nope', true, 1), '/Ungültig/'), 'Sperre: ungültiger Schlüssel');

// ---------- Limits ----------
rl_reset();
$lim = [];
for ($i = 0; $i < RV_PER_MIN + 3; $i++) $lim[] = throws(fn() => rv_toggle($U['c'], $K2, $votable), '/Zu viele/');
t(!$lim[RV_PER_MIN - 1] && $lim[RV_PER_MIN] && end($lim), 'Ratenbegrenzung: ' . RV_PER_MIN . ' Aktionen pro Minute');
rl_reset();
$db->prepare('DELETE FROM roadmap_votes WHERE user_id = ?')->execute([$U['c']]);
$db->prepare('DELETE FROM roadmap_vote_log WHERE user_id = ?')->execute([$U['c']]);
$li = $db->prepare('INSERT INTO roadmap_vote_log (user_id, created) VALUES (?, ?)');
for ($i = 0; $i < RV_PER_DAY; $i++) $li->execute([$U['c'], time() - 100]);
t(throws(fn() => rv_toggle($U['c'], $K1, $votable), '/Tageslimit/'), 'Tageslimit für neue Stimmen');
$db->prepare('DELETE FROM roadmap_vote_log WHERE user_id = ?')->execute([$U['c']]);

// ---------- Sortierung ----------
$rows = [['x', 'planned', $K1], ['y', 'planned', $K2], ['z', 'wip', '00000000000000a3']];
$cnt = [$K2 => 5, '00000000000000a3' => 5, $K1 => 1];
t(array_column(rv_sort($rows, $cnt), 2) === [$K2, '00000000000000a3', $K1], 'Sortierung nach Stimmen, bei Gleichstand bleibt die Reihenfolge');
t(array_column(rv_sort($rows, []), 2) === [$K1, $K2, '00000000000000a3'], 'ohne Stimmen: Plan-Reihenfolge');

// ---------- Aufräumen ----------
$db->prepare('INSERT INTO roadmap_votes (item_key, user_id, created) VALUES (?, ?, ?)')->execute([$K1, 987654, time()]);
t(rv_cleanup() >= 1 && (int)q1('SELECT COUNT(*) FROM roadmap_votes WHERE user_id = 987654') === 0, 'Aufräumen: Stimmen gelöschter Konten');
$db->exec('DELETE FROM roadmap_votes'); $db->exec('DELETE FROM roadmap_locks');

// ---------- Seite (HTTP) ----------
w94b_server(['Roadmap.php', 'admin.php']);
$jA = w94b_login($U['a']); $jB = w94b_login($U['b']); $jE = w94b_login($U['ed']);
$g = req('/Roadmap.php');
t($g['code'] === 200 && str_contains($g['body'], 'class="rm-vb"') && str_contains($g['body'], 'zum Abstimmen anmelden') && !str_contains($g['body'], 'name="rm_act"'), 'Gast: Stimmen-Anzeige mit Anmelde-Link, keine Formulare');
t(str_contains($g['body'], '18+ ***') && !str_contains($g['body'], 'Erweiterungen für Spielzeug') && !str_contains($g['body'], 'Gemeinsames Safeword') && !str_contains($g['body'], 'Szenen-Vorlagen mit Zeitplan'), '18+-Punkte nur als „🔞 ***“');
t(!str_contains($g['body'], 'Muster am Musik-Takt ausrichten') && !str_contains($g['body'], 'Lokaler Szenen-Begleiter ohne Cloud') && !str_contains($g['body'], 'Ein-Klick-Privat für alle Geräte'), 'Ausblick 6.0–10.0: Punkte der Spalte „🔞 NSFW-Major“ nur als „🔞 ***“');
preg_match_all('/id="v([0-9a-f]{16})"/', $g['body'], $m);
$ids = array_values(array_unique($m[1]));
t(count($ids) > 50, 'abstimmbare Punkte auf der Seite (' . count($ids) . ')');
$page = req('/Roadmap.php', $jA);
preg_match_all('/<form method="POST" action="Roadmap.php" class="rm-vf">(?:<input type="hidden" name="_csrf"[^>]*>)?<input type="hidden" name="rm_act" value="vote"><input type="hidden" name="key" value="([0-9a-f]{16})"/', $page['body'], $m);
$keys = array_values(array_unique($m[1]));
t(count($keys) > 20 && str_contains($page['body'], 'name="_csrf"') && str_contains($page['body'], 'aria-pressed="false"'), 'angemeldet: Stimmen-Formulare mit CSRF-Feld (' . count($keys) . ')');
$kA = $keys[1]; $kB = $keys[2];   // zwei Punkte desselben Themas (Spalte Planung, Thema „Als Nächstes“) (Sortierung gilt je Gruppe); bei Statusänderungen ggf. anpassen
// 18+ und erledigt (Schlüssel wie in Roadmap.php: sha1 der Gruppe + Text)
$kAdult = substr(sha1('5x|5.8 – 🔞 NSFW 2.0|Erweiterungen für Spielzeug, Szenen und Avatar-Systeme'), 0, 16);
$kDone = substr(sha1('5x|Bereits erschienen: 5.0 – 5.2|Avatar-Presets: Outfits und Zustände speichern, laden, als Makro-Schritt'), 0, 16);
t(!in_array($kAdult, $keys, true) && !str_contains($page['body'], $kAdult) && !in_array($kDone, $keys, true), '18+- und erledigte Punkte haben keinen Stimmen-Knopf');
$p = ['rm_act' => 'vote', 'key' => $kA];
$r = req('/Roadmap.php', '', $p);
t(in_array($r['code'], [302, 403], true) && str_contains($r['head'], 'admin.php?next=') && (int)q1('SELECT COUNT(*) FROM roadmap_votes') === 0, 'Gast darf nicht abstimmen (Weiterleitung zur Anmeldung)');
$r = req('/Roadmap.php', $jA, $p, ['X-CSRF-Token: falsch']);
t($r['code'] === 403 && (int)q1('SELECT COUNT(*) FROM roadmap_votes') === 0, 'falsches CSRF-Token → 403, keine Stimme');
$r = req('/Roadmap.php', $jA, $p);
t($r['code'] === 302 && str_contains($r['head'], '#v' . $kA) && (int)q1('SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ?', [$kA]) === 1, 'Stimme per Formular (mit CSRF) → zurück zum Punkt');
$page = req('/Roadmap.php', $jA);
t(str_contains($page['body'], 'Deine Stimme zählt') && str_contains($page['body'], 'aria-pressed="true"') && !str_contains(req('/Roadmap.php', $jA)['body'], 'Deine Stimme zählt'), 'Rückmeldung einmalig, eigener Knopf „gedrückt“');
$r = req('/Roadmap.php', $jA, $p);
t((int)q1('SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ?', [$kA]) === 0, 'zweiter Klick nimmt die Stimme zurück');
$r = req('/Roadmap.php', $jA, ['rm_act' => 'vote', 'key' => $kAdult]); $r = req('/Roadmap.php', $jA, ['rm_act' => 'vote', 'key' => $kDone]); $r = req('/Roadmap.php', $jA, ['rm_act' => 'vote', 'key' => 'zzz']);
t((int)q1('SELECT COUNT(*) FROM roadmap_votes') === 0 && str_contains(req('/Roadmap.php', $jA)['body'], 'rm-flash err'), '18+, erledigt, Unsinn: keine Stimme, Fehlermeldung');
rl_reset();
// Sortierung nach Stimmen: B bekommt zwei Stimmen und rückt vor A (gleiche Gruppe, direkt nebeneinander)
req('/Roadmap.php', $jA, ['rm_act' => 'vote', 'key' => $kB]); req('/Roadmap.php', $jB, ['rm_act' => 'vote', 'key' => $kB]);
$def = req('/Roadmap.php'); $srt = req('/Roadmap.php?sort=votes');
$pos = fn(string $body, string $k) => (int)strpos($body, 'id="v' . $k . '"');
t($pos($def['body'], $kA) < $pos($def['body'], $kB) && $pos($srt['body'], $kB) < $pos($srt['body'], $kA), 'Standard: Plan-Reihenfolge; ?sort=votes: meistgewählt zuerst');
t(str_contains($srt['body'], 'nach Stimmen sortiert') && str_contains($srt['body'], 'rm-top10') && str_contains($srt['body'], '▲ 2'), 'Sortier-Hinweis, Liste „Beliebteste Wünsche“, Zähler');
// Sperre über die Seite
$r = req('/Roadmap.php', $jA, ['rm_act' => 'lock', 'key' => $kA, 'lock' => '1']);
t($r['code'] === 403 && (int)q1('SELECT COUNT(*) FROM roadmap_locks') === 0, 'Sperren ohne Recht → 403');
$edit = req('/Roadmap.php?edit=1', $jE);
t(str_contains($edit['body'], 'name="rm_act" value="lock"') && str_contains($edit['body'], 'Abstimmung sperren'), 'Bearbeitungsmodus zeigt Sperr-Knöpfe');
$r = req('/Roadmap.php', $jE, ['rm_act' => 'lock', 'key' => $kA, 'lock' => '1', 'edit' => '1']);
t($r['code'] === 302 && str_contains($r['head'], 'edit=1') && (int)q1('SELECT COUNT(*) FROM roadmap_locks WHERE item_key = ?', [$kA]) === 1, 'Besitzerin sperrt die Abstimmung');
$r = req('/Roadmap.php', $jB, ['rm_act' => 'vote', 'key' => $kA]);
t((int)q1('SELECT COUNT(*) FROM roadmap_votes WHERE item_key = ?', [$kA]) === 0 && str_contains(req('/Roadmap.php', $jB)['body'], 'gesperrt'), 'gesperrt: neue Stimme abgelehnt, Hinweis');
t(str_contains(req('/Roadmap.php')['body'], '🔒'), 'gesperrt: für alle sichtbar');
$r = req('/Roadmap.php', $jE, ['rm_act' => 'lock', 'key' => $kA, 'lock' => '0']);
t((int)q1('SELECT COUNT(*) FROM roadmap_locks') === 0, 'Besitzerin öffnet wieder');
$r = req('/Roadmap.php', $jE, ['rm_act' => 'lock', 'key' => $kAdult, 'lock' => '1']);
t((int)q1('SELECT COUNT(*) FROM roadmap_locks') === 0, '18+-Punkte lassen sich nicht sperren/ansprechen');
// Alte Statusfunktion bleibt: Status ändern per roadmap_csrf nur mit Recht
$r = req('/Roadmap.php?api=status', $jA, ['key' => $kA, 'status' => 'done', 'csrf' => 'x']);
t($r['code'] === 403, 'Status-Schnittstelle bleibt geschützt');
// 12.12.: angemeldet + Verified 18+ → Klartext; Gast, ohne 18+ und bei Panik → nur „🔞 ***“ (zentrale Prüfung botsso_verified18)
$adultTxt = ['Muster am Musik-Takt ausrichten', 'Boob-Funktion im Chat', 'Neue Schnittstellen für weitere Geräte und Inhalte', 'Protokoll nur lokal und verschlüsselt, auf Wunsch automatisch gelöscht'];
$seesAny = fn(array $r) => (bool)array_filter($adultTxt, fn($x) => str_contains($r['body'], $x));
t(!$seesAny(req('/Roadmap.php')) && !$seesAny(req('/Roadmap.php', $jA)), 'Gast und Konto ohne Verified 18+ sehen keinen 18+-Text (auch nicht die Spalte „🔞 NSFW-Major“)');
require_once $root . '/inc/modules/vrchat.php'; require_once $root . '/inc/modules/nexusacct.php';
$vB = 'usr_' . substr(md5('rv94b' . microtime()), 0, 8) . '-1111-2222-3333-444444444444';
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$U['b']]);
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$U['b'], $vB, 'BenVR', '', time()]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vB, 'BenVR', time(), time(), time(), time() + 86400]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vB]);
$rb = req('/Roadmap.php', $jB);
t(array_reduce($adultTxt, fn($c, $x) => $c && str_contains($rb['body'], $x), true) && !str_contains($rb['body'], $kAdult) && stripos($rb['head'], 'no-store') !== false, 'Verified 18+: Klartext sichtbar, weiter ohne Stimmen-Knopf, Seite nicht zwischengespeichert');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 0 WHERE vrc_id = ?')->execute([$vB]);
t(!$seesAny(req('/Roadmap.php', $jB)), 'NSFW-Schalter aus → wieder maskiert');
nx_db()->prepare('UPDATE nexus_accounts SET nsfw_on = 1 WHERE vrc_id = ?')->execute([$vB]);
set_setting('discord_nsfw_off', '1');
t(!$seesAny(req('/Roadmap.php', $jB)), 'Panik → für alle maskiert');
set_setting('discord_nsfw_off', '');
w94b_done();
