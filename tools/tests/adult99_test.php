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

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$tag = bin2hex(random_bytes(3));
$id = fn(string $c) => 'usr_' . substr(md5($c . $tag), 0, 8) . '-1111-2222-3333-444444444444';
$who = fn(string $c, bool $nsfw = true, bool $mod = false) => ['vrc_id' => $id($c), '_nsfw' => $nsfw, '_mod' => $mod];
$A = $who('a'); $B = $who('b'); $C = $who('c'); $D = $who('d'); $M = $who('m', true, true); $Mx = $who('mx', false, true); $L = $who('l', false);
$act = fn(array $w, string $a, array $in = []) => cl_action($w, $a, $in);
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
for ($i = 0; $i < 12; $i++) { try { $ids[] = (int)$act($C, 'tpl_save', ['kind' => 'scene', 'title' => 'Massen ' . $i, 'body' => $scene])['item']['id']; } catch (NcError $e) { break; } }
$okn = 0; $lastErr = '';
foreach ($ids as $x) { try { $act($B, 'tpl_report', ['id' => $x, 'reason' => 'spam']); $okn++; } catch (NcError $e) { $lastErr = $e->getMessage(); } }
t(count($ids) === 10 && $okn === 10, "[$engine] mehrere Meldungen am Tag möglich");
$more = [];
for ($i = 0; $i < 12; $i++) { try { $more[] = (int)$act($D, 'tpl_save', ['kind' => 'scene', 'title' => 'Mehr ' . $i, 'body' => $scene])['item']['id']; } catch (NcError $e) { break; } }
foreach ($more as $x) { try { $act($B, 'tpl_report', ['id' => $x, 'reason' => 'spam']); $okn++; } catch (NcError $e) { $lastErr = $e->getMessage(); } }
t($okn === 18 && str_contains($lastErr, 'Höchstens 20'), "[$engine] höchstens 20 Meldungen am Tag je Person");
// Löschen räumt Meldungen mit auf
$act($A, 'tpl_del', ['id' => $tid]);
$st = nc_db()->prepare('SELECT COUNT(*) FROM adult_tpl_reports WHERE tpl_id = ?'); $st->execute([$tid]);
t((int)$st->fetchColumn() === 0, "[$engine] Löschen der Vorlage entfernt ihre Meldungen");
// Oberfläche: App und Webseite zeigen Lizenz und Melden, alle Texte maskiert
foreach ([$root . '/assets/js/nexus-adult.js'] as $f) {
    $js = file_get_contents($f);
    t(str_contains($js, "call('tpl_report'") && str_contains($js, "call('tpl_license'") && str_contains($js, 'esc(t.license_label)') && str_contains($js, 'esc(r.note)'), "[$engine] " . basename($f) . ': Lizenz/Melden, maskiert');
}

rmrf($tmp);
echo ($fails ? "\n$fails von $n Tests fehlgeschlagen ($engine)\n" : "\nAlle $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
