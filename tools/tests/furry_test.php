<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für GhostCommunity · Furry (inc/modules/furry.php, community.php Ansicht „Furry“, club_events.con, Furry-Hub-Migration 6):
 * Fursona im Community-Profil (dieselben Daten wie der Furry Hub), Sichtbarkeit privat/Freunde/alle, Suche nur „alle“, Blockierte und
 * Gesperrte ausgeschlossen, Bremse, Ref-Sheet über GhostDrop (Art-/Größen-/SFW-Prüfung), Furry-Clubs, Con-Tag und Filter im Kalender.
 * Nur Attrappen: Wegwerf-Ordner, Test-Konten, selbst erzeugte Bilder – kein Netz, nie gegen die echte Datenbank.
 *   php tools/tests/furry_test.php          (SQLite)      php tools/ci/my.php tools/tests/furry_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnfury-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('UPL_DIR', $tmp . '/upload');
mkdir(UPL_DIR, 0755, true);
file_put_contents(UPL_DIR . '/upload.conf', "host=up.gn.example.test\nsite=https://gn.example.test\n");
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/nexusweb.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/furry.php';
require_once $root . '/inc/modules/upload.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function rl_reset(): void { foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo 'Datenbank: ' . $engine . "\n";
$db = site_db(); $nx = nx_db();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
upl_schema();
foreach (UPL_DEFAULTS as $k => $v) set_setting($k, $v);
$tag = bin2hex(random_bytes(3));
$one = function (PDO $d, string $sql, array $p = []) { $s = $d->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };

$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['FyUse' . $tag]); $rUse = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rUse, 'community.use']);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['FyNone' . $tag]); $rNone = (int)$db->lastInsertId();
$PW = 'Test-Passwort-123!';
$U = [];
foreach (['ann', 'bob', 'cat', 'dan', 'eve', 'fox', 'ban', 'nob'] as $k) $U[$k] = auth_create('fy' . $k . $tag, $PW, $k === 'nob' ? $rNone : $rUse, 'Fy ' . ucfirst($k));
$MASS = [];   // alle Konten VOR dem ersten Zugriff anlegen (fh_user_names() merkt sich die Liste je Anfrage)
for ($i = 0; $i < FY_SEARCH_MAX + 5; $i++) $MASS[] = auth_create('fym' . $i . $tag, $PW, $rUse, 'Fy Mass' . $i);
$user = fn(string $k) => user_load($U[$k]);
$A = fn(string $k, string $act, array $in = []) => gid_action($user($k), $act, $in);
$gn = fn(string $k) => 'gn_' . $U[$k];
foreach (['ann', 'bob', 'cat', 'dan', 'eve', 'fox', 'ban'] as $k) gid_who($user($k));   // gn_-Konten anlegen

function gd_png(int $w = 40, int $h = 30): string {
    $im = imagecreatetruecolor($w, $h); imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, 200, 120, 40));
    ob_start(); imagepng($im); return (string)ob_get_clean();
}

// ---------- Migration 6, gleiche Daten wie der Furry Hub ----------
$cols = db_columns(fh_db(), 'sonas');
t(in_array('cvis', $cols, true) && in_array('ref_drop', $cols, true), 'Furry-Hub-Migration 6: Spalten cvis und ref_drop (' . $engine . ')');
t((int)fh_db()->query('PRAGMA user_version')->fetchColumn() >= 6, 'Furry-Hub-Schema-Version >= 6');
t($A('ann', 'fursona')['fursona'] === null, 'noch keine Fursona: null');

// ---------- Farbwörter ----------
t(fy_color_word('#ff0000') === 'rot' && fy_color_word('#0000ff') === 'blau' && fy_color_word('#00ff00') === 'gruen' && fy_color_word('#808080') === 'grau'
    && fy_color_word('#000000') === 'schwarz' && fy_color_word('#ffffff') === 'weiss' && fy_color_word('#c9722d') === 'orange' && fy_color_word('#5a3a1e') === 'braun'
    && fy_color_word('#ffe040') === 'gelb' && fy_color_word('#9040d0') === 'lila' && fy_color_word('#ff80c0') === 'pink' && fy_color_word('#20d0d0') === 'tuerkis', 'Farbwörter aus Hex (rot, blau, grün, grau, schwarz, weiß, orange, braun, gelb, lila, pink, türkis)');
t(fy_color_query('Red') === 'rot' && fy_color_query('grün') === 'gruen' && fy_color_query('#0000ff') === 'blau' && fy_color_query('blabla') === '' && fy_color_query('') === '', 'Farbsuche: Wörter (de/en), Hex, Unbekanntes → leer');

// ---------- Speichern, Prüfungen ----------
t(err(fn() => $A('ann', 'fursona_save', ['name' => '  ', 'species' => 'Fuchs']), '/Namen/'), 'Fursona ohne Namen → abgelehnt');
t(err(fn() => $A('ann', 'fursona_save', ['name' => 'Rusty', 'colors' => ['rot']]), '/#rrggbb/'), 'ungültige Farbe → abgelehnt');
$r = $A('ann', 'fursona_save', ['name' => 'Rusty', 'species' => 'Rotfuchs', 'bio' => 'Mag Beeren', 'colors' => ['#c9722d', '#f3e2c7', '#38d5e6'], 'vis' => 'all']);
t($r['fursona']['name'] === 'Rusty' && $r['fursona']['vis'] === 'all' && $r['fursona']['colors'][0] === '#c9722d', 'Fursona speichern (Name, Art, Farben, Sichtbarkeit)');
$hub = fh_sona((int)$U['ann']);
t($hub && $hub['name'] === 'Rusty' && $hub['species'] === 'Rotfuchs' && $hub['look']['main'] === '#c9722d' && $hub['look']['second'] === '#f3e2c7' && $hub['look']['markC'] === '#38d5e6', 'dieselben Daten wie im Furry Hub (keine doppelte Haltung)');
$r = $A('bob', 'fursona_save', ['name' => 'Kuro', 'species' => 'Wolf', 'colors' => ['#101010', '#808080', '#ff0000'], 'vis' => 'badvalue']);
t($r['fursona']['vis'] === 'private', 'unbekannte Sichtbarkeit → „nur ich“ (Vorgabe)');
// Hub-Fursona mit Galerie bleibt beim Speichern aus der Community erhalten
fh_db()->prepare('UPDATE sonas SET traits = ?, pronouns = ? WHERE user_id = ?')->execute([json_encode(['lieb']), 'er/ihn', (int)$U['bob']]);
$A('bob', 'fursona_save', ['name' => 'Kuro', 'species' => 'Wolf', 'colors' => ['#101010', '#808080', '#ff0000'], 'vis' => 'private']);
$rowB = fy_row((int)$U['bob']);
t($rowB['pronouns'] === 'er/ihn' && json_decode($rowB['traits'], true) === ['lieb'], 'Speichern aus der Community lässt Pronomen/Eigenschaften der Hub-Fursona unberührt');
t(err(fn() => $A('nob', 'fursona'), '/Recht/'), 'ohne Recht community.use → abgelehnt');
t(err(fn() => $A('nob', 'fursona_search', ['q' => 'x']), '/Recht/'), 'Suche ohne Recht → abgelehnt');
t(err(fn() => gid_action(null, 'fursona_search', ['q' => 'x']), '/anmelden/'), 'Suche als Gast → abgelehnt');

// ---------- Sichtbarkeit ----------
$view = fn(string $viewer, string $target) => $A($viewer, 'fursona', ['id' => $gn($target)])['fursona'];
t($view('bob', 'ann')['name'] === 'Rusty', 'Sichtbarkeit „alle“: andere angemeldete Nutzer sehen die Fursona');
$p = $view('bob', 'ann');
t(!array_key_exists('pronouns', $p) && !array_key_exists('ref_url', $p) && !array_key_exists('traits', $p) && !array_key_exists('gallery', $p), 'fremde Ansicht enthält keine Pronomen, Links, Eigenschaften, Galerie');
t($view('ann', 'bob') === null, 'Sichtbarkeit „nur ich“: andere sehen nichts (gleiche Antwort wie „gibt es nicht“)');
t($view('bob', 'cat') === null, 'Person ohne Fursona: null');
fy_set_vis((int)$U['bob'], 'friends');
t($view('ann', 'bob') === null, 'Sichtbarkeit „Freunde“: ohne gegenseitiges Folgen nichts');
$A('ann', 'follow', ['id' => $gn('bob'), 'on' => '1']);
t($view('ann', 'bob') === null, 'einseitiges Folgen reicht nicht');
$A('bob', 'follow', ['id' => $gn('ann'), 'on' => '1']);
t($view('ann', 'bob')['name'] === 'Kuro', 'gegenseitiges Folgen (Freunde) → sichtbar');
t($view('bob', 'bob')['name'] === 'Kuro' && $A('bob', 'fursona')['fursona']['vis'] === 'friends', 'eigene Fursona immer sichtbar (mit Sichtbarkeit)');
$A('ann', 'block', ['id' => $gn('bob'), 'on' => '1']);
t($view('ann', 'bob') === null && $view('bob', 'ann') === null, 'Blockieren: in beide Richtungen unsichtbar (auch „alle“/Freunde)');
$A('ann', 'block', ['id' => $gn('bob'), 'on' => '0']);
t($view('bob', 'ann')['name'] === 'Rusty', 'Blockierung aufgehoben → wieder sichtbar');
fy_set_vis((int)$U['bob'], 'private');
t($view('ann', 'bob') === null, 'zurück auf „nur ich“ → sofort unsichtbar');
t(err(fn() => fy_set_vis((int)$U['cat'], 'all'), '/noch keine/'), 'Sichtbarkeit ohne Fursona → Hinweis');

// ---------- Suche ----------
foreach ([['cat', 'Mimi', 'Katze', ['#808080', '#ffffff', '#ff80c0']], ['dan', 'Blau', 'Drache', ['#2040d0', '#101010', '#ffe040']], ['eve', 'Hidden', 'Fuchs', ['#c9722d', '#ffffff', '#000000']], ['fox', 'Fi%na', 'Fuchs', ['#ff0000', '#ffffff', '#000000']], ['ban', 'Banned', 'Fuchs', ['#c9722d', '#ffffff', '#000000']]] as [$k, $nm, $sp, $co]) {
    $A($k, 'fursona_save', ['name' => $nm, 'species' => $sp, 'colors' => $co, 'vis' => $k === 'eve' ? 'friends' : 'all']);
}
$names = fn(array $r) => array_column($r['items'], 'name');
$s = $A('bob', 'fursona_search', ['species' => 'Fuchs']);
t(in_array('Rusty', $names($s), true) && in_array('Fi%na', $names($s), true) && !in_array('Hidden', $names($s), true), 'Suche nach Art: nur Sichtbarkeit „alle“ (Freunde-Fursona fehlt)');
t(!in_array('Kuro', $names($A('ann', 'fursona_search', ['q' => 'Kuro'])), true), 'Suche: „nur ich“/„Freunde“ nie auffindbar (auch nicht für Freunde)');
t(!in_array('Rusty', $names($A('ann', 'fursona_search', ['q' => 'Rusty'])), true), 'Suche findet nicht sich selbst');
t($names($A('bob', 'fursona_search', ['q' => 'mim'])) === ['Mimi'], 'Suche nach Name (Teilwort)');
t($names($A('bob', 'fursona_search', ['color' => 'blau'])) === ['Blau'], 'Suche nach Farbe (Wort „blau“ trifft Hauptfarbe)');
t(in_array('Mimi', $names($A('bob', 'fursona_search', ['color' => '#ff80c0'])), true), 'Suche nach Farbe (Hex → Farbwort „pink“, auch Zweit-/Akzentfarbe)');
t($names($A('bob', 'fursona_search', ['species' => 'Fuchs', 'color' => 'rot'])) === ['Fi%na'], 'Art und Farbe zusammen');
t(err(fn() => $A('bob', 'fursona_search', ['color' => 'glibberig']), '/Farbe/'), 'unbekannte Farbe → klare Meldung');
t($A('bob', 'fursona_search', ['q' => '%'])['items'] === [] || $names($A('bob', 'fursona_search', ['q' => '%'])) === ['Fi%na'], 'Platzhalter „%“ wird als Zeichen gesucht, nicht als Joker');
t($A('bob', 'fursona_search', ['q' => '_____'])['items'] === [], 'Platzhalter „_“ wird als Zeichen gesucht');
$hit = $A('bob', 'fursona_search', ['q' => 'Mimi'])['items'][0];
t($hit['id'] === gid_pub_of((int)$U['cat']) && !array_key_exists('pronouns', $hit) && $hit['ref'] === '' && !isset($hit['look']), 'Treffer: öffentliche Kennung, keine Pronomen/Bild/Rohdaten');
$A('bob', 'block', ['id' => $gn('cat'), 'on' => '1']);
t(!in_array('Mimi', $names($A('bob', 'fursona_search', ['q' => 'Mimi'])), true), 'Blockierte (von mir) in der Suche ausgeschlossen');
$A('cat', 'block', ['id' => $gn('dan'), 'on' => '1']);
t(!in_array('Blau', $names($A('cat', 'fursona_search', ['q' => 'Blau'])), true) && !in_array('Mimi', $names($A('dan', 'fursona_search', ['q' => 'Mimi'])), true), 'Blockieren wirkt in beide Richtungen auch in der Suche');
$nx->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$gn('ban')]);
t(!in_array('Banned', $names($A('bob', 'fursona_search', ['q' => 'Banned'])), true), 'gesperrtes Konto in der Suche ausgeschlossen');
t($view('ann', 'ban') === null, 'gesperrtes Konto: Profil-Fursona unsichtbar');
// Entscheidung Lead 2026-12-19: auch Community-Sperre/Auszeit (comm_sanctions) blendet die Fursona für andere aus
$nx->prepare('DELETE FROM comm_sanctions WHERE vrc_id = ?')->execute([$gn('fox')]);
$nx->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, ?, 0, ?, ?, ?)')->execute([$gn('fox'), time() + 3600, 'Test', 'mod', time()]);
t(!in_array('Fi%na', $names($A('bob', 'fursona_search', ['q' => 'Fi'])), true) && $view('bob', 'fox') === null, 'Community-Sperre (Auszeit): Fursona in Suche und Ansicht ausgeblendet');
$nx->prepare('DELETE FROM comm_sanctions WHERE vrc_id = ?')->execute([$gn('fox')]);
t(in_array('Fi%na', $names($A('bob', 'fursona_search', ['q' => 'Fi'])), true) && $view('bob', 'fox')['name'] === 'Fi%na', 'nach Ende der Sperre wieder sichtbar');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['dan']]);
t(!in_array('Blau', $names($A('ann', 'fursona_search', ['q' => 'Blau'])), true), 'deaktiviertes Konto in der Suche ausgeschlossen');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['dan']]);
// Bremse
rl_reset();
$over = false;
for ($i = 0; $i < FY_SEARCH_PER_MIN + 3; $i++) { try { $A('fox', 'fursona_search', ['q' => 'a' . $i]); } catch (Throwable $e) { if (str_contains($e->getMessage(), 'Zu viele')) { $over = true; break; } } }
t($over && $i === FY_SEARCH_PER_MIN, 'Bremse: ab der ' . (FY_SEARCH_PER_MIN + 1) . '. Suche in einer Minute „Zu viele Suchen“');
t(!err(fn() => $A('eve', 'fursona_search', ['q' => 'Mimi'])), 'Bremse gilt je Konto (anderes Konto sucht weiter)');
rl_reset();
// Trefferzahl begrenzt
$more = 0;
foreach ($MASS as $i => $k) {
    $u = user_load($k); gid_who($u);
    gid_action($u, 'fursona_save', ['name' => 'Masse' . $i, 'species' => 'Dachs', 'vis' => 'all']); $more++;
}
t(count($A('ann', 'fursona_search', ['species' => 'Dachs'])['items']) === FY_SEARCH_MAX, 'höchstens ' . FY_SEARCH_MAX . ' Treffer je Suche');
rl_reset();

// ---------- Ref-Sheet über GhostDrop ----------
$ua = $user('ann');
t(err(fn() => fy_ref_store($user('cat'), gd_png(), 'a.png', '127.0.0.1', false), '/jugendfrei/'), 'Ref-Sheet ohne SFW-Bestätigung → abgelehnt');
t(err(fn() => fy_ref_store($user('nob'), gd_png(), 'a.png', '127.0.0.1', true), '/Fursona/'), 'Ref-Sheet ohne Fursona → abgelehnt');
t(err(fn() => fy_ref_store($ua, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'x.png', '127.0.0.1', true), '/PNG, JPEG, WebP oder GIF/'), 'SVG (auch als „.png“ benannt) → abgelehnt');
t(err(fn() => fy_ref_store($ua, "%PDF-1.4\n" . str_repeat('x', 100), 'x.png', '127.0.0.1', true), '/PNG, JPEG, WebP oder GIF/'), 'PDF → abgelehnt');
t(err(fn() => fy_ref_store($ua, gd_png() . str_repeat("\0", FY_REF_MAX), 'big.png', '127.0.0.1', true), '/zu groß/'), 'größer als 5 MB → abgelehnt');
t(err(fn() => fy_ref_store($ua, '', 'x.png', '127.0.0.1', true), '/Keine Datei/'), 'leere Datei → abgelehnt');
$r1 = fy_ref_store($ua, gd_png(), 'ref.png', '127.0.0.1', true);
$id1 = (string)fy_row((int)$U['ann'])['ref_drop'];
$drop1 = upl_row($id1);
t($id1 !== '' && $drop1 && $drop1['user_id'] === (int)$U['ann'] && $drop1['status'] === 'active' && str_starts_with($r1['ref'], 'https://up.gn.example.test/' . $id1 . '.'), 'Ref-Sheet liegt bei GhostDrop, gehört dem eigenen Konto, Adresse auf der Upload-Herkunft');
t($view('bob', 'ann')['ref'] === $r1['ref'] && $A('ann', 'fursona')['fursona']['ref'] === $r1['ref'], 'Ref-Sheet erscheint in Profil und eigener Ansicht');
$r2 = fy_ref_store($ua, gd_png(60, 40), 'ref2.png', '127.0.0.1', true);
t(upl_row($id1) === null || upl_row($id1)['status'] !== 'active', 'neues Ref-Sheet ersetzt das alte (altes bei GhostDrop gelöscht)');
$id2 = (string)fy_row((int)$U['ann'])['ref_drop'];
upl_block($id2, null, 'Test-Sperre');
t($view('bob', 'ann')['ref'] === '', 'von der Moderation gesperrtes Ref-Sheet wird nicht mehr gezeigt');
upl_unblock($id2, $user('ann'));
fy_ref_remove($ua);
t((string)fy_row((int)$U['ann'])['ref_drop'] === '' && ($x = upl_row($id2)) && $x['status'] !== 'active', 'Ref-Sheet entfernen: Zuordnung leer, Datei bei GhostDrop gelöscht');
fy_ref_store($ua, gd_png(), 'ref3.png', '127.0.0.1', true);
fy_forget($ua);
$ra = fy_row((int)$U['ann']);
t($ra['cvis'] === null && (string)$ra['ref_drop'] === '' && $ra['name'] === 'Rusty', 'fy_forget: Sichtbarkeitswahl zurückgesetzt (NULL), Ref-Sheet weg, Hub-Fursona bleibt');
$A('ann', 'fursona_vis', ['vis' => 'all']);
set_setting('discord_nsfw_off', '1');
t(err(fn() => fy_ref_store($ua, gd_png(), 'p.png', '127.0.0.1', true), '/Not-Aus/'), 'Not-Aus: neues Ref-Sheet gesperrt (GhostDrop)');
set_setting('discord_nsfw_off', '');
upl_db()->prepare('INSERT INTO upload_bans (user_id, reason, by_id, created) VALUES (?, ?, 0, ?)')->execute([(int)$U['ann'], 'Test', time()]);
t(err(fn() => fy_ref_store($ua, gd_png(), 'p.png', '127.0.0.1', true), '/ausgeschlossen/'), 'vom Hochladen ausgeschlossenes Konto → abgelehnt');
upl_db()->prepare('DELETE FROM upload_bans WHERE user_id = ?')->execute([(int)$U['ann']]);

// ---------- Furry-Clubs, Con-Tag, Kalender ----------
$slug = 'fur' . $tag;
$c = $A('ann', 'club_create', ['data' => json_encode(['name' => 'Furry-Treff ' . $tag, 'slug' => $slug, 'descr' => 'Test', 'topic' => 'furry', 'join_mode' => 'open', 'listed' => 1, 'rules' => str_repeat('Regel ', 5)])]);
$slug2 = 'oth' . $tag;
$A('ann', 'club_create', ['data' => json_encode(['name' => 'Anderer Club ' . $tag, 'slug' => $slug2, 'descr' => 'Test', 'topic' => 'musik', 'join_mode' => 'open', 'listed' => 1, 'rules' => str_repeat('Regel ', 5)])]);
$fc = array_column(fy_clubs(gid_who($user('bob'))), 'slug');
t(in_array($slug, $fc, true) && !in_array($slug2, $fc, true), 'Furry-Clubs: nur Clubs mit Thema „furry“');
t(!array_filter(fy_clubs(gid_who($user('bob'))), fn($x) => !empty($x['adult'])), 'Furry-Clubs: nie 18+');
$t0 = time() + 5 * 86400;
$e1 = $A('ann', 'club_event_save', ['data' => json_encode(['club' => $slug, 'title' => 'EuroFurCon ' . $tag, 'starts' => $t0, 'ends' => $t0 + 7200, 'place' => 'Hamburg', 'con' => 1])]);
$e2 = $A('ann', 'club_event_save', ['data' => json_encode(['club' => $slug, 'title' => 'Stammtisch ' . $tag, 'starts' => $t0 + 86400, 'ends' => $t0 + 90000])]);
$e3 = $A('ann', 'club_event_save', ['data' => json_encode(['club' => $slug2, 'title' => 'Konzert ' . $tag, 'starts' => $t0 + 3600, 'ends' => $t0 + 9000, 'con' => 1])]);
$cal = fn(array $f) => array_column($A('bob', 'club_calendar', ['data' => json_encode($f)])['items'], 'title');
t(in_array('EuroFurCon ' . $tag, $cal(['con' => '1']), true) && !in_array('Stammtisch ' . $tag, $cal(['con' => '1']), true), 'Kalender-Filter „Con“: nur Events mit Tag');
t(in_array('Stammtisch ' . $tag, $cal(['topic' => 'furry']), true) && !in_array('Konzert ' . $tag, $cal(['topic' => 'furry']), true), 'Kalender-Filter „Furry“ (Club-Thema)');
t(in_array('Stammtisch ' . $tag, $cal([]), true) && in_array('Konzert ' . $tag, $cal([]), true), 'ohne Filter: alle Events');
$ev = array_values(array_filter($A('bob', 'club_calendar', ['data' => json_encode(['con' => '1'])])['items'], fn($x) => $x['title'] === 'EuroFurCon ' . $tag))[0] ?? [];
t(($ev['con'] ?? null) === true, 'Event meldet den Tag „con“');
$ct = array_column(fy_cons(gid_who($user('bob'))), 'title');
t(in_array('EuroFurCon ' . $tag, $ct, true) && in_array('Konzert ' . $tag, $ct, true) && !in_array('Stammtisch ' . $tag, $ct, true), 'Furry-Ansicht: nächste Cons = Events mit Tag „Con“');
$A('ann', 'club_event_save', ['data' => json_encode(['club' => $slug2, 'id' => $e3['id'], 'title' => 'Konzert ' . $tag, 'starts' => $t0 + 3600, 'ends' => $t0 + 9000, 'con' => 0])]);
t(!in_array('Konzert ' . $tag, array_column(fy_cons(gid_who($user('bob'))), 'title'), true), 'Tag „Con“ lässt sich wieder entfernen');
$A('ann', 'club_event_save', ['data' => json_encode(['club' => $slug, 'id' => $e2['id'], 'title' => 'Stammtisch ' . $tag, 'starts' => $t0 + 86400, 'ends' => $t0 + 90000])]);
t(!in_array('Stammtisch ' . $tag, array_column(fy_cons(gid_who($user('bob'))), 'title'), true), 'Event ohne „con“-Feld beim Speichern bleibt ohne Tag');
t(in_array('con', db_columns(nx_db(), 'club_events'), true), 'Spalte club_events.con (additiv)');
$cl = fy_con_links();
t(is_array($cl) && !array_filter($cl, fn($l) => preg_match('/nsfw|18\+/i', $l['cat'] . $l['title'])) && !array_filter($cl, fn($l) => !str_starts_with($l['url'], 'http')), 'Con-Links aus dem Furry Hub: nie 18+, nur http(s)');

// ---------- Seite (Quelltext-Prüfungen, a11y/CSP-nah) ----------
$src = (string)file_get_contents($root . '/community.php');
t(str_contains($src, "guard_post();\n    \$_GET['v'] = 'furry'") && str_contains($src, "gid_who(\$me);   // Sperren"), 'community.php: Furry-Formulare über guard_post() und gid_who() (Sitzung, CSRF, Sperren)');
t(!preg_match('~<script(?![^>]*src=)[^>]*>~', $src) && !preg_match('~\sstyle="~', (string)substr($src, (int)strpos($src, "elseif (\$id === 'furry')"))), 'community.php: keine Inline-Skripte/-Styles im Furry-Bereich');
t(!preg_match('~nsfw\.php|darkroom|erp\b~i', (string)file_get_contents($root . '/inc/modules/furry.php')), 'furry.php verweist nirgends auf 18+');

// ---------- Furry Hub: öffentliche Ausgaben beachten die aktive Wahl ----------
$hubNames = fn($as) => array_column(fh_sonas($as), 'name');
fh_db()->prepare('UPDATE sonas SET cvis = NULL WHERE user_id = ?')->execute([(int)$U['eve']]);   // eve: nie gewählt
t((int)$U['eve'] > 0 && in_array('Hidden', $hubNames(null), true), 'Hub: nie gewählt (NULL) → wie bisher für Gäste sichtbar');
fy_set_vis((int)$U['eve'], 'all');
t(in_array('Hidden', $hubNames(null), true) && in_array('Hidden', $hubNames((int)$U['bob']), true), 'Hub: „alle“ → sichtbar');
fy_set_vis((int)$U['eve'], 'private');
t(!in_array('Hidden', $hubNames(null), true) && !in_array('Hidden', $hubNames((int)$U['bob']), true) && in_array('Hidden', $hubNames((int)$U['eve']), true), 'Hub: „nur ich“ → nur die Person selbst (nicht Gäste, nicht andere)');
fy_set_vis((int)$U['eve'], 'friends');
t(!in_array('Hidden', $hubNames(null), true) && !in_array('Hidden', $hubNames((int)$U['bob']), true), 'Hub: „Freunde“ → Gäste und Nicht-Freunde sehen sie nicht');
$A('eve', 'follow', ['id' => $gn('bob'), 'on' => '1']);
t(!in_array('Hidden', $hubNames((int)$U['bob']), true), 'Hub: „Freunde“ → einseitiges Folgen reicht nicht');
$A('bob', 'follow', ['id' => $gn('eve'), 'on' => '1']);
t(in_array('Hidden', $hubNames((int)$U['bob']), true) && !in_array('Hidden', $hubNames((int)$U['cat']), true), 'Hub: „Freunde“ → gegenseitige Freunde sehen sie, andere nicht');
t(!fh_sona_visible((int)$U['eve'], null, 'friends') && fh_sona_visible((int)$U['eve'], (int)$U['eve'], 'private') && fh_sona_visible(1, null, null), 'fh_sona_visible: Gast/Selbst/NULL');
fh_db()->prepare("INSERT INTO guestbook (user_id, msg, paw, ts) VALUES (?, 'Hallo', '#f3c262', ?)")->execute([(int)$U['eve'], time()]);
fh_db()->prepare("UPDATE sonas SET avatar_svg = '<svg xmlns=\"http://www.w3.org/2000/svg\"></svg>' WHERE user_id = ?")->execute([(int)$U['eve']]);
fy_set_vis((int)$U['eve'], 'private');
$gb = array_values(array_filter(fh_guestbook((int)$U['cat']), fn($x) => $x['msg'] === 'Hallo'))[0] ?? [];
$gbMe = array_values(array_filter(fh_guestbook((int)$U['eve']), fn($x) => $x['msg'] === 'Hallo'))[0] ?? [];
t($gb && array_key_exists('avatar', $gb) && $gb['avatar'] === null && is_array($gbMe['avatar'] ?? null), 'Hub-Gästebuch: Aussehen der versteckten Fursona nur für die Person selbst');
t(($gb['avatar_url'] ?? 'x') === '' && ($gbMe['avatar_url'] ?? '') !== '', 'Hub-Gästebuch: Fursona-Bild (Avatar) der versteckten Fursona nur für die Person selbst');
fy_set_vis((int)$U['eve'], 'friends');

// ---------- Kontolöschung: Ref-Sheet und Hub-Zeile weg ----------
$ud = $user('dan');
fy_ref_store($ud, gd_png(), 'del.png', '127.0.0.1', true);
$delId = (string)fy_row((int)$U['dan'])['ref_drop'];
t($delId !== '' && upl_row($delId)['status'] === 'active', 'vor der Löschung: Ref-Sheet aktiv');
gid_forget_user((int)$U['dan']);
t(upl_row($delId)['status'] !== 'active' && fy_row((int)$U['dan']) === null, 'gid_forget_user: Ref-Sheet bei GhostDrop gelöscht, Fursona-Zeile weg');
gid_forget_user((int)$U['dan']);
t(true, 'gid_forget_user: zweimal aufrufen ist harmlos');
t(substr_count((string)file_get_contents($root . '/admin.php'), 'konto_loeschen($u)') === 2 && str_contains((string)file_get_contents($root . '/inc/modules/me.php'), 'konto_loeschen($u)') && str_contains((string)file_get_contents($root . '/inc/modules/konto_loeschen.php'), 'gid_forget_user($x[\'uid\'])'), 'alle drei Löschwege (me.php, admin.php ×2) laufen über konto_loeschen mit gid_forget_user');

// ---------- HTTP (eingebauter Server, Sitzung + CSRF) ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("UPL_DIR", ' . var_export(UPL_DIR, true) . '); $_SERVER["REMOTE_ADDR"] = "127.0.0.9"; '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo "ok"; exit; }'
    . ' if ($f === "community.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
require_once __DIR__ . '/_csrf.php';
$http = function (string $path, string $jar = '', $post = null, bool $csrf = true) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $hdr = ['Origin: http://127.0.0.1:' . $port];
    if ($jar !== '' && $csrf) $hdr = array_merge($hdr, test_csrf_hdr($tmp . '/' . $jar));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $hdr, CURLOPT_HEADER => true];
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $tmp . '/' . $jar; $o[CURLOPT_COOKIEFILE] = $tmp . '/' . $jar; }
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = is_array($post) && !array_filter($post, fn($v) => $v instanceof CURLFile) ? http_build_query($post) : $post; }
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return [$code, substr($r, 0, $hs), substr($r, $hs)];
};
[$c, , $b] = $http('/community.php?v=furry');
t($c === 200 && str_contains($b, 'id="fursona"') && !str_contains($b, 'name="gcfury"') && str_contains($b, 'Anmeldung mit GhostID nötig') && !str_contains($b, 'Fatal error'), 'HTTP Gast: Furry-Ansicht ohne Formulare, mit Anmelde-Hinweis');
$http('/__login?uid=' . $U['fox'], 'jf');
[$c, $h, $b] = $http('/community.php?v=furry', 'jf');
t($c === 200 && str_contains($b, 'name="gcfury" value="save"') && str_contains($b, 'id="fursuche"') && str_contains($b, 'id="furclubs"') && str_contains($b, 'id="furcons"') && str_contains($b, 'href="furhub.php"') && str_contains($b, 'value="Fi%na"'), 'HTTP: Furry-Ansicht mit Fursona-Formular, Suche, Clubs, Cons, Hub-Link');
t(preg_match('~Cache-Control: no-store~i', $h) && preg_match('~X-Robots-Tag: noindex~i', $h), 'HTTP: Furry-Ansicht nie zwischenspeichern, nicht indexieren');
[$c] = $http('/community.php?v=furry', 'jf', ['gcfury' => 'save', 'name' => 'Hack'], false);
t($c === 403 && (fy_row((int)$U['fox'])['name'] ?? '') !== 'Hack', 'HTTP: Fursona speichern ohne CSRF-Token → 403, nichts gespeichert');
[$c, $h] = $http('/community.php?v=furry', 'jf', ['gcfury' => 'save', 'name' => 'Foxi', 'species' => 'Fuchs', 'bio' => 'Hallo', 'c1' => '#ff0000', 'c2' => '#ffffff', 'c3' => '#000000', 'vis' => 'friends']);
$rw = fy_row((int)$U['fox']);
t($c === 303 && str_contains($h, 'fm=saved') && $rw['name'] === 'Foxi' && $rw['cvis'] === 'friends', 'HTTP: Fursona speichern → 303 mit Bestätigung, Sichtbarkeit gespeichert');
[$c, , $b] = $http('/community.php?v=furry', 'jf', ['gcfury' => 'save', 'name' => 'Foxi', 'c1' => 'rot', 'vis' => 'all']);
t($c === 200 && str_contains($b, 'role="alert"') && str_contains($b, '#rrggbb') && fy_row((int)$U['fox'])['cvis'] === 'friends', 'HTTP: ungültige Farbe → Fehlermeldung, nichts geändert');
$tmpPng = $tmp . '/ref.png'; file_put_contents($tmpPng, gd_png(50, 50));
[$c, , $b] = $http('/community.php?v=furry', 'jf', ['gcfury' => 'ref', 'ref' => new CURLFile($tmpPng, 'image/png', 'ref.png')]);
t($c === 200 && str_contains($b, 'jugendfrei') && (string)fy_row((int)$U['fox'])['ref_drop'] === '', 'HTTP: Ref-Sheet ohne SFW-Bestätigung → abgelehnt');
[$c, $h] = $http('/community.php?v=furry', 'jf', ['gcfury' => 'ref', 'sfw' => '1', 'ref' => new CURLFile($tmpPng, 'image/png', 'ref.png')]);
t($c === 303 && str_contains($h, 'fm=ref') && (string)fy_row((int)$U['fox'])['ref_drop'] !== '', 'HTTP: Ref-Sheet hochladen → bei GhostDrop gespeichert');
file_put_contents($tmp . '/fake.png', '<svg xmlns="http://www.w3.org/2000/svg"/>');
[$c, , $b] = $http('/community.php?v=furry', 'jf', ['gcfury' => 'ref', 'sfw' => '1', 'ref' => new CURLFile($tmp . '/fake.png', 'image/png', 'fake.png')]);
t($c === 200 && str_contains($b, 'PNG, JPEG, WebP oder GIF'), 'HTTP: falsche Datei (SVG als .png) → abgelehnt');
[$c, , $b] = $http('/community.php?v=furry&fs=1&species=Dachs&q=&color=', 'jf');
t($c === 200 && str_contains($b, 'Treffer') && str_contains($b, 'Masse') && !str_contains($b, '<b>Foxi</b>'), 'HTTP: Suche zeigt Treffer (nicht die eigene Fursona)');
$http('/__login?uid=' . $U['nob'], 'jn');
[$c, , $b] = $http('/community.php?v=furry', 'jn', ['gcfury' => 'save', 'name' => 'Nope']);
t($c === 200 && str_contains($b, 'Recht') && !fy_row((int)$U['nob']), 'HTTP: ohne Recht community.use → nichts gespeichert');
[$c, , $b] = $http('/community.php?v=furry&fs=1&q=Masse', 'jn');
t($c === 200 && !str_contains($b, 'Masse0') && !str_contains($b, 'class="fy-hits"'), 'HTTP: ohne Recht keine Suchergebnisse');
if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }

rmrf($tmp);
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
exit($fails ? 1 : 0);
