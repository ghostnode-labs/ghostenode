<?php
/**
 * Tests für 9.9 🔞 Vorlagen-Bibliothek: Lizenz-Hinweis und Meldeweg (inc/modules/adult99.php, adult.php).
 * Tor (Verified 18+ + NSFW), nur die teilende Person setzt die Lizenz, Melden einmal je Person, Zurückhalten ab 3 Meldungen bzw.
 * sofort beim Grund „minor“, Mods entscheiden (nur mit eigener 18+-Freigabe), Ändern hebt ein Zurückhalten nicht auf.
 *   php tools/tests/adult99_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/adult99_test.php          (Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Nur Testdaten, kein echtes Konto. NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gna99-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require $root . '/inc/modules/clubs.php';
require $root . '/inc/modules/adult94.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$tag = bin2hex(random_bytes(3));
$id = fn(string $c) => 'usr_' . substr(md5($c . $tag), 0, 8) . '-1111-2222-3333-444444444444';
$who = fn(string $c, bool $nsfw = true, bool $mod = false) => ['vrc_id' => $id($c), '_nsfw' => $nsfw, '_mod' => $mod, '_mod18' => $mod && $nsfw];
$A = $who('a'); $B = $who('b'); $C = $who('c'); $D = $who('d'); $M = $who('m', true, true); $Mx = $who('mx', false, true); $L = $who('l', false);
$act = fn(array $w, string $a, array $in = []) => cl_action($w, $a, $in);
$sc = fn(int $sec) => ['steps' => [['pattern' => 'puls', 'strength' => 50, 'speed' => 1, 'seconds' => $sec]], 'rounds' => 1, 'ramp' => 0];   // eindeutiger Inhalt je Dauer
$scene = ['steps' => [['pattern' => 'welle', 'strength' => 40, 'speed' => 1, 'seconds' => 30], ['pause' => true, 'seconds' => 10]], 'rounds' => 2, 'ramp' => 10];

// ---------- Tor ----------
foreach (['tpl_meta' => [], 'tpl_license' => ['id' => 1, 'license' => 'private'], 'tpl_report' => ['id' => 1, 'reason' => 'spam'], 'tpl_reports' => []] as $a => $in)
    t(throws(fn() => $act($L, $a, $in), '/NSFW|Moderator/'), "[$engine] ohne 18+-Freigabe gesperrt: $a");
t(throws(fn() => $act($Mx, 'tpl_reports'), '/NSFW/'), "[$engine] Mod ohne eigene 18+-Freigabe sieht keine Meldungen");
t(throws(fn() => $act($A, 'tpl_reports'), '/Moderator/'), "[$engine] Meldungs-Liste nur für Mods");
$meta = $act($A, 'tpl_meta');
t(isset($meta['licenses']['adapt'], $meta['licenses']['nopass'], $meta['reasons']['minor']), "[$engine] Lizenzen und Gründe");

// ---------- Lizenz ----------
$s = $act($A, 'tpl_save', ['kind' => 'scene', 'title' => 'Ruhiger Abend', 'descr' => 'zum Testen', 'body' => $scene, 'license' => 'credit']);
$tid = (int)$s['item']['id'];
t($s['item']['license'] === 'credit' && $s['item']['license_label'] !== '', "[$engine] Lizenz beim Teilen gesetzt");
$s2 = $act($A, 'tpl_save', ['kind' => 'scene', 'title' => 'Zweite', 'body' => $scene, 'license' => 'quatsch']);
t($s2['item']['license'] === 'adapt', "[$engine] unbekannte Lizenz → Standard „frei anpassen“");
t(throws(fn() => $act($B, 'tpl_license', ['id' => $tid, 'license' => 'adapt']), '/nur die Person/'), "[$engine] fremde Lizenz nicht änderbar");
t(throws(fn() => $act($A, 'tpl_license', ['id' => $tid, 'license' => 'x']), '/Unbekannte Lizenz/'), "[$engine] nur feste Lizenzen");
t($act($A, 'tpl_license', ['id' => $tid, 'license' => 'private'])['item']['license'] === 'private', "[$engine] eigene Lizenz änderbar");
$lst = $act($B, 'tpl_list', ['mine' => false]);
$row = array_values(array_filter($lst['items'], fn($x) => $x['id'] === $tid))[0] ?? null;
t($row && $row['license'] === 'private' && !isset($row['reports']), "[$engine] Liste zeigt Lizenz, Nicht-Mods keine Meldungen");

// ---------- Melden ----------
t(throws(fn() => $act($A, 'tpl_report', ['id' => $tid, 'reason' => 'spam']), '/eigene Vorlage/'), "[$engine] eigene Vorlage nicht meldbar");
t(throws(fn() => $act($B, 'tpl_report', ['id' => $tid, 'reason' => 'x']), '/Grund/'), "[$engine] Grund Pflicht");
$r = $act($B, 'tpl_report', ['id' => $tid, 'reason' => 'copyright', 'note' => str_repeat('n', 500)]);
t(!$r['held'], "[$engine] 1. Meldung: bleibt sichtbar");
t(throws(fn() => $act($B, 'tpl_report', ['id' => $tid, 'reason' => 'spam']), '/schon gemeldet/'), "[$engine] nur eine Meldung je Person");
t($act($B, 'tpl_get', ['id' => $tid])['item']['reported'] === true, "[$engine] eigene Meldung wird angezeigt");
$act($C, 'tpl_report', ['id' => $tid, 'reason' => 'harm']);
$r = $act($D, 'tpl_report', ['id' => $tid, 'reason' => 'consent']);
t($r['held'] === true, "[$engine] 3. Meldung verschiedener Personen: zurückgehalten");
$lst = $act($B, 'tpl_list', []);
t(!array_filter($lst['items'], fn($x) => $x['id'] === $tid), "[$engine] zurückgehalten: nicht mehr in der Liste");
t(throws(fn() => $act($B, 'tpl_get', ['id' => $tid]), '/nicht gefunden/'), "[$engine] zurückgehalten: nicht abrufbar");
t(throws(fn() => $act($B, 'tpl_rate', ['id' => $tid, 'stars' => 1]), '/nicht gefunden/'), "[$engine] zurückgehalten: nicht bewertbar");
t(throws(fn() => $act($who('z'), 'tpl_report', ['id' => $tid, 'reason' => 'spam']), '/nicht gefunden/'), "[$engine] zurückgehalten: nicht meldbar (nur Sichtbares)");
// Mods ohne eigene 18+-Freigabe: weder lesen noch entscheiden noch löschen
t(throws(fn() => $act($Mx, 'tpl_queue', []), '/NSFW/'), "[$engine] Mod ohne 18+: Prüf-Warteschlange gesperrt");
t(throws(fn() => $act($Mx, 'tpl_queue', ['id' => $tid, 'ok' => 1]), '/NSFW/') && $act($A, 'tpl_get', ['id' => $tid])['item']['status'] === 'pending', "[$engine] Mod ohne 18+: keine Entscheidung");
t(throws(fn() => $act($Mx, 'tpl_del', ['id' => $tid]), '/NSFW/'), "[$engine] Mod ohne 18+: Löschen gesperrt");
t(throws(fn() => $act($Mx, 'tpl_get', ['id' => $tid]), '/NSFW/'), "[$engine] Mod ohne 18+: Abruf gesperrt");
// Ändern durch die Person hebt das Zurückhalten nicht auf
$e = $act($A, 'tpl_save', ['id' => $tid, 'kind' => 'scene', 'title' => 'Ruhiger Abend 2', 'body' => $scene]);
t($e['item']['status'] === 'pending', "[$engine] Ändern hebt das Zurückhalten nicht auf");
// Mods
$rep = $act($M, 'tpl_reports');
$it = array_values(array_filter($rep['items'], fn($x) => $x['id'] === $tid))[0] ?? null;
t($it && count($it['reports']) === 3 && mb_strlen($it['reports'][0]['note']) === 300, "[$engine] Mod sieht 3 Meldungen (Notiz gekürzt)");
$q = $act($M, 'tpl_queue', []);
t((bool)array_filter($q['items'], fn($x) => $x['id'] === $tid), "[$engine] in der Prüf-Warteschlange");
$act($M, 'tpl_queue', ['id' => $tid, 'ok' => 1]);
t(!array_filter($act($M, 'tpl_reports')['items'], fn($x) => $x['id'] === $tid), "[$engine] Entscheidung schließt die Meldungen");
t($act($B, 'tpl_get', ['id' => $tid])['item']['status'] === 'ok', "[$engine] freigegeben: wieder sichtbar");
// Grund „minor“: sofort zurückgehalten
$t2 = (int)$s2['item']['id'];
$r = $act($B, 'tpl_report', ['id' => $t2, 'reason' => 'minor']);
t($r['held'] === true && $act($A, 'tpl_get', ['id' => $t2])['item']['status'] === 'pending', "[$engine] Hinweis auf Minderjährige: sofort zurückgehalten");
// von Mods ausgeblendet → Ändern macht es nicht wieder sichtbar
$act($M, 'tpl_queue', ['id' => $t2, 'ok' => 0]);
$e = $act($A, 'tpl_save', ['id' => $t2, 'kind' => 'scene', 'title' => 'Zweite neu', 'body' => $scene]);
t($e['item']['status'] === 'hidden', "[$engine] ausgeblendet bleibt ausgeblendet, auch nach Ändern");
// Tageslimit
$ids = [];
for ($i = 0; $i < 12; $i++) { try { $ids[] = (int)$act($C, 'tpl_save', ['kind' => 'scene', 'title' => 'Massen ' . $i, 'body' => $sc(100 + $i)])['item']['id']; } catch (NcError $e) { break; } }
$okn = 0; $lastErr = '';
foreach ($ids as $x) { try { $act($B, 'tpl_report', ['id' => $x, 'reason' => 'spam']); $okn++; } catch (NcError $e) { $lastErr = $e->getMessage(); } }
t(count($ids) === 10 && $okn === 10, "[$engine] mehrere Meldungen am Tag möglich");
$more = [];
for ($i = 0; $i < 12; $i++) { try { $more[] = (int)$act($D, 'tpl_save', ['kind' => 'scene', 'title' => 'Mehr ' . $i, 'body' => $sc(200 + $i)])['item']['id']; } catch (NcError $e) { break; } }
foreach ($more as $x) { try { $act($B, 'tpl_report', ['id' => $x, 'reason' => 'spam']); $okn++; } catch (NcError $e) { $lastErr = $e->getMessage(); } }
t($okn === 18 && str_contains($lastErr, 'Höchstens 20'), "[$engine] höchstens 20 Meldungen am Tag je Person");
// Löschen ohne offene/bestätigte Meldungen: endgültig, Meldungs-Ergebnisse bleiben (Zuverlässigkeit)
$act($A, 'tpl_del', ['id' => $tid]);
$st = nc_db()->prepare('SELECT COUNT(*) FROM adult_templates WHERE id = ?'); $st->execute([$tid]);
$st2 = nc_db()->prepare("SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ?"); $st2->execute([$tid]);
$st3 = nc_db()->query("SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = 0 AND outcome = 'rejected'");
t((int)$st->fetchColumn() === 0 && (int)$st2->fetchColumn() === 0 && (int)$st3->fetchColumn() === 3, "[$engine] Löschen: Vorlage weg, Meldungs-Ergebnisse bleiben (ohne Bezug zur Vorlage, tpl_id 0)");
// ---------- weiches Löschen, Hash, Protokoll ----------
$H = $who('h'); $I = $who('i');
$z = (int)$act($H, 'tpl_save', ['kind' => 'scene', 'title' => 'Zett', 'body' => $sc(300)])['item']['id'];
$act($I, 'tpl_report', ['id' => $z, 'reason' => 'harm', 'note' => 'Beleg']);
$act($H, 'tpl_del', ['id' => $z]);
$st = nc_db()->prepare('SELECT status FROM adult_templates WHERE id = ?'); $st->execute([$z]);
t($st->fetchColumn() === 'deleted' && ad99_open_reports($z) === 1, "[$engine] offene Meldungen: Löschen durch Teilende nur weich, Meldung bleibt");
t(!array_filter($act($H, 'tpl_list', ['mine' => 1])['items'], fn($x) => $x['id'] === $z) && throws(fn() => $act($H, 'tpl_get', ['id' => $z]), '/nicht gefunden/'), "[$engine] weich gelöscht: für alle unsichtbar");
t(throws(fn() => $act($H, 'tpl_save', ['id' => $z, 'kind' => 'scene', 'title' => 'Zett', 'body' => $sc(301)]), '/eigene Vorlage/'), "[$engine] weich gelöscht: nicht mehr änderbar");
t((bool)array_filter($act($M, 'tpl_reports')['items'], fn($x) => $x['id'] === $z), "[$engine] Mods sehen die Meldung weiter");
$re = $act($H, 'tpl_save', ['kind' => 'scene', 'title' => 'Zett neu', 'body' => $sc(300)]);
t($re['item']['status'] === 'pending', "[$engine] gleicher Inhalt erneut hochgeladen → Prüfung");
t($act($H, 'tpl_save', ['kind' => 'scene', 'title' => 'Anders', 'body' => $sc(360)])['item']['status'] === 'ok', "[$engine] anderer Inhalt geht normal");
$act($M, 'tpl_queue', ['id' => $z, 'ok' => 1]);
$st = nc_db()->prepare('SELECT COUNT(*) FROM adult_templates WHERE id = ?'); $st->execute([$z]);
t((int)$st->fetchColumn() === 0 && ad99_open_reports($z) === 0, "[$engine] Mod-Freigabe einer weich gelöschten Vorlage löscht sie endgültig");
$st = nc_db()->prepare("SELECT outcome FROM adult_tpl_reports WHERE vrc_id = ? AND tpl_id = 0"); $st->execute([$I['vrc_id']]);
t($st->fetchColumn() === 'rejected', "[$engine] … Meldungs-Ergebnis bleibt für die Zuverlässigkeit");
t(str_contains($re['msg'], 'früher gesperrt'), "[$engine] Hinweis beim erneuten Hochladen nennt die frühere Sperre");
$aud = function (string $like): int { $st = site_db()->prepare('SELECT COUNT(*) FROM event_log WHERE action LIKE ? AND nsfw = 1'); $st->execute([$like]); return (int)$st->fetchColumn(); };
$old = site_db()->prepare("SELECT COUNT(*) FROM audit_log WHERE action LIKE ? OR detail LIKE ?"); $old->execute(['%Vorlagen%', '%usr_%' . $tag . '%']);
t((int)$old->fetchColumn() === 0, "[$engine] altes Protokoll ohne 18+-Einzelheiten (nur „🔞 ***“)");
t($aud('18+-Vorlagen: Mod-Entscheidung%') >= 3 && $aud('18+-Vorlagen: Hinweis auf Minderjährige%') >= 1 && $aud('18+-Vorlagen: Gesperrter Inhalt%') >= 1, "[$engine] Mod-Entscheidungen, Minderjährigen-Hinweise und gesperrte Uploads protokolliert");

// ---------- erneut zurückhalten nach Mod-Freigabe: ab 2 neuen Meldungen ----------
$y = (int)$act($H, 'tpl_save', ['kind' => 'scene', 'title' => 'Ypsilon', 'body' => $sc(310)])['item']['id'];
foreach (['r1', 'r2', 'r3'] as $k) $act($who($k), 'tpl_report', ['id' => $y, 'reason' => 'spam']);
$act($M, 'tpl_queue', ['id' => $y, 'ok' => 1]);
$r = $act($who('r4'), 'tpl_report', ['id' => $y, 'reason' => 'spam']);
t(!$r['held'], "[$engine] nach Freigabe: 1 neue Meldung hält nicht zurück");
$r = $act($who('r5'), 'tpl_report', ['id' => $y, 'reason' => 'spam']);
t($r['held'], "[$engine] nach Freigabe: ab 2 neuen Meldungen wieder zurückgehalten");

// ---------- Zuverlässigkeit und Tageslimit für Minderjährigen-Hinweise ----------
$G = $who('g'); $E = $who('e'); $F = $who('f');
$gs = []; for ($i = 0; $i < 8; $i++) $gs[] = (int)$act($G, 'tpl_save', ['kind' => 'scene', 'title' => 'Gee ' . $i, 'body' => $sc(400 + $i)])['item']['id'];
for ($i = 0; $i < 3; $i++) { $act($E, 'tpl_report', ['id' => $gs[$i], 'reason' => 'spam']); $act($M, 'tpl_queue', ['id' => $gs[$i], 'ok' => 1]); }
t(!ad99_reliable($E['vrc_id']) && ad99_reliable($B['vrc_id']), "[$engine] 3 abgelehnte Meldungen → unzuverlässig");
$r = $act($E, 'tpl_report', ['id' => $gs[3], 'reason' => 'minor']);
$rep = $act($M, 'tpl_reports')['items'];
$it = array_values(array_filter($rep, fn($x) => $x['id'] === $gs[3]))[0] ?? null;
t(!$r['held'] && $it && $it['urgent'] && $it['reports'][0]['reliable'] === false && $rep[0]['urgent'], "[$engine] unzuverlässig: Minderjährigen-Hinweis hält nicht sofort zurück, landet aber ganz oben bei den Mods");
$held = 0; for ($i = 4; $i < 8; $i++) $held += $act($F, 'tpl_report', ['id' => $gs[$i], 'reason' => 'minor'])['held'] ? 1 : 0;
t($held === 3, "[$engine] Sofort-Rückhalt je Person höchstens 3× am Tag");

// ---------- Sperrliste unabhängig von der Vorlage ----------
$P = $who('p'); $Q = $who('q');
$w = (int)$act($P, 'tpl_save', ['kind' => 'scene', 'title' => 'Weh', 'body' => $sc(500)])['item']['id'];
$act($Q, 'tpl_report', ['id' => $w, 'reason' => 'harm']);
$act($M, 'tpl_queue', ['id' => $w, 'ok' => 0]);
$act($P, 'tpl_del', ['id' => $w]);
t(ad_tpl_row($w)['status'] === 'deleted', "[$engine] ausgeblendet → Löschen durch Teilende nur weich");
$x = $act($P, 'tpl_save', ['kind' => 'scene', 'title' => 'Weh nochmal', 'body' => $sc(500)])['item'];
t($x['status'] === 'pending', "[$engine] ausblenden → löschen → neu hochladen ⇒ Prüfung");
$alt = ['steps' => [['pause' => true, 'seconds' => 20], ['pattern' => 'puls', 'strength' => 52, 'speed' => 2, 'seconds' => 503]], 'rounds' => 3, 'ramp' => 5];
$v = $act($who('p2'), 'tpl_save', ['kind' => 'scene', 'title' => 'Leicht anders', 'descr' => 'neu', 'body' => ['steps' => [['pattern' => 'puls', 'strength' => 48, 'speed' => 1, 'seconds' => 497]], 'rounds' => 4, 'ramp' => 20]])['item'];
t($v['status'] === 'pending', "[$engine] kleine Änderungen (Stärke/Dauer gerundet, Runden, Tempo, Titel) ⇒ trotzdem Prüfung");
t(ad99_hash('scene', json_encode(['steps' => [['pattern' => 'a', 'strength' => 50, 'seconds' => 30], ['pause' => true, 'seconds' => 15]]])) === ad99_hash('scene', json_encode(['steps' => [['pause' => true, 'seconds' => 16], ['pattern' => 'a', 'strength' => 51, 'seconds' => 31]]])), "[$engine] Hash unabhängig von Reihenfolge und kleinen Abweichungen");
// Mod blendet eine weich gelöschte Vorlage aus → bleibt gelöscht
$u = (int)$act($P, 'tpl_save', ['kind' => 'scene', 'title' => 'Uhu', 'body' => $sc(520)])['item']['id'];
$act($Q, 'tpl_report', ['id' => $u, 'reason' => 'spam']);
$act($P, 'tpl_del', ['id' => $u]);
$act($M, 'tpl_queue', ['id' => $u, 'ok' => 0]);
t(ad_tpl_row($u)['status'] === 'deleted' && !array_filter($act($P, 'tpl_list', ['mine' => 1])['items'], fn($x) => $x['id'] === $u), "[$engine] weich gelöscht bleibt gelöscht, auch nach Mod-Ausblenden");
// nach 90 Tagen endgültig löschen, Hash und Ergebnis bleiben
nc_db()->prepare('UPDATE adult_templates SET updated = ? WHERE id = ?')->execute([time() - 91 * 86400, $u]);
t(ad99_cleanup() >= 1 && throws(fn() => ad_tpl_row($u)), "[$engine] weich gelöscht: nach 90 Tagen endgültig weg");
$st = nc_db()->prepare("SELECT COUNT(*) FROM adult_tpl_reports WHERE vrc_id = ? AND outcome = 'upheld' AND tpl_id = 0"); $st->execute([$Q['vrc_id']]);
t((int)$st->fetchColumn() === 1 && $act($P, 'tpl_save', ['kind' => 'scene', 'title' => 'Uh 2', 'body' => $sc(520)])['item']['status'] === 'pending', "[$engine] … Ergebnis und Sperre bleiben");
// 18+-Export/-Löschung: eigene Meldungen dabei, Meldungen über eigene Vorlagen bleiben ohne Personenbezug, Sperre bleibt
$exp = a94_collect(0, $Q['vrc_id']);
t(count($exp['data']['adult_tpl_reports'] ?? []) >= 2, "[$engine] 18+-Export enthält die eigenen Meldungen");
$k = (int)$act($P, 'tpl_save', ['kind' => 'scene', 'title' => 'Kaa', 'body' => $sc(540)])['item']['id'];
$act($Q, 'tpl_report', ['id' => $k, 'reason' => 'harm']);
$act($who("b2"), 'tpl_report', ['id' => $k, 'reason' => 'harm']);
a94_delete(0, $Q['vrc_id']);
$st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE vrc_id = ?'); $st->execute([$Q['vrc_id']]);
t((int)$st->fetchColumn() === 0, "[$engine] 18+-Löschung entfernt die eigenen Meldungen");
a94_delete(0, $P['vrc_id']);
$st = nc_db()->prepare('SELECT COUNT(*) FROM adult_templates WHERE author = ?'); $st->execute([$P['vrc_id']]);
$st2 = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ?'); $st2->execute([$k]);
$st3 = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = 0 AND vrc_id = ?'); $st3->execute([$who('b2')['vrc_id']]);
t((int)$st->fetchColumn() === 0 && (int)$st2->fetchColumn() === 0 && (int)$st3->fetchColumn() === 1, "[$engine] Meldungen über gelöschte Vorlagen bleiben (tpl_id 0, kein Bezug zur Person)");
t($act($who('p3'), 'tpl_save', ['kind' => 'scene', 'title' => 'Weh wieder', 'body' => $sc(500)])['item']['status'] === 'pending', "[$engine] von Mods ausgeblendeter Inhalt bleibt nach „alle 18+-Daten löschen“ gesperrt");
t($act($who('p4'), 'tpl_save', ['kind' => 'scene', 'title' => 'Kaa wieder', 'body' => $sc(540)])['item']['status'] === 'ok', "[$engine] nur gemeldeter (unbestätigter) Inhalt wird nicht fest gesperrt");

// ---------- Kopie + bestellte Meldung + Löschen blockiert nicht das Original (Probe 3) ----------
$V = $who('vic'); $X = $who('atk'); $Y = $who('acc'); $Z = $who('third');
$victim = ['steps' => [['pattern' => 'welle', 'strength' => 52, 'speed' => 1, 'seconds' => 30], ['pause' => true, 'seconds' => 10]], 'rounds' => 5, 'ramp' => 0];
$copy   = ['steps' => [['pause' => true, 'seconds' => 12], ['pattern' => 'welle', 'strength' => 48, 'speed' => 2, 'seconds' => 33]], 'rounds' => 1, 'ramp' => 20];
$vt = $act($V, 'tpl_save', ['kind' => 'scene', 'title' => 'Opfer', 'body' => $victim])['item'];
$ct = $act($X, 'tpl_save', ['kind' => 'scene', 'title' => 'Kopie', 'body' => $copy])['item'];
$act($Y, 'tpl_report', ['id' => $ct['id'], 'reason' => 'spam']);
$act($X, 'tpl_del', ['id' => $ct['id']]);
$st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_blocked WHERE chash = ?'); $st->execute([ad_tpl_row($vt['id'])['chash']]);
t((int)$st->fetchColumn() === 0, "[$engine] weiches Löschen mit nur offener Meldung sperrt nicht fest");
t($act($V, 'tpl_save', ['id' => $vt['id'], 'kind' => 'scene', 'title' => 'Opfer neu', 'descr' => 'x', 'body' => $victim])['item']['status'] === 'ok', "[$engine] Original der Autorin bleibt ok (auch beim Bearbeiten)");
t($act($Z, 'tpl_save', ['kind' => 'scene', 'title' => 'Dritte', 'body' => $victim])['item']['status'] === 'pending', "[$engine] neuer Upload gleichen Inhalts: vorläufig in Prüfung");
// Mod blendet etwas aus und gibt es später frei → Sperre aufgehoben (protokolliert)
$ht = (int)$act($V, 'tpl_save', ['kind' => 'scene', 'title' => 'Hin und her', 'body' => $sc(580)])['item']['id'];
$act($Y, 'tpl_report', ['id' => $ht, 'reason' => 'harm']);
$act($M, 'tpl_queue', ['id' => $ht, 'ok' => 0]);
t($act($who('h2'), 'tpl_save', ['kind' => 'scene', 'title' => 'Kopie 2', 'body' => $sc(580)])['item']['status'] === 'pending', "[$engine] ausgeblendet → fest gesperrt");
$act($M, 'tpl_queue', ['id' => $ht, 'ok' => 1]);
$st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_blocked WHERE chash = ?'); $st->execute([ad_tpl_row($ht)['chash']]);
t((int)$st->fetchColumn() === 0 && $aud('18+-Vorlagen: Sperre aufgehoben%') >= 1, "[$engine] Mod-Freigabe hebt die Sperre auf (protokolliert)");
// Aufräumen läuft auch im Aufgabenplaner
t(str_contains(file_get_contents($root . '/inc/core/tasks.php'), 'ad99_cleanup()'), "[$engine] Aufräumen im Aufgabenplaner (cron.php → cleanup)");
$cols = array_map('strtolower', array_keys(nc_db()->query('SELECT * FROM adult_tpl_blocked LIMIT 1')->fetch(PDO::FETCH_ASSOC) ?: []));
sort($cols);
t($cols === ['chash', 'created', 'id', 'reason'], "[$engine] Sperrliste ohne Personenbezug");

// Oberfläche: App und Webseite zeigen Lizenz und Melden, alle Texte maskiert
foreach ([$root . '/assets/js/nexus-adult.js'] as $f) {
    $js = file_get_contents($f);
    t(str_contains($js, "call('tpl_report'") && str_contains($js, "call('tpl_license'") && str_contains($js, 'esc(t.license_label)') && str_contains($js, 'esc(r.note)'), "[$engine] " . basename($f) . ': Lizenz/Melden, maskiert');
}

rmrf($tmp);
echo ($fails ? "\n$fails von $n Tests fehlgeschlagen ($engine)\n" : "\nAlle $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
