<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für GhostCommunity LGBTQIA+ (inc/modules/gcqueer.php, ghostid.php act=queer_*, clubs.php Safe Space/Pride, nexuscomm.php Melde-Vorrang):
 * Einwilligung nötig (nichts gespeichert ohne), Widerruf löscht sofort, Sichtbarkeit je Stufe (privat/Freunde/alle), Blockierte sehen nichts,
 * nichts in Profil/Feed/Suche/Schnittstellen/Export für Fremde, eigener Export enthält die Angaben, Kontolöschung löscht sie,
 * Safe-Space-Filter, Pride-Filter, Melde-Vorrang in der Moderations-Warteschlange. Nur Testkonten, kein Netz außer 127.0.0.1.
 *   php tools/tests/gcqueer_test.php          (SQLite)      php tools/ci/my.php tools/tests/gcqueer_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngcq-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/gcqueer.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/me.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nx = nx_db();
set_setting('discord_nsfw_off', '');
$tag = bin2hex(random_bytes(3));
$one = function (PDO $d, string $sql, array $p = []) { $s = $d->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };

$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GcqUse' . $tag]); $rUse = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rUse, 'community.use']);
$PW = 'Test-Passwort-123!';
$U = [];
foreach (['ann', 'bob', 'cat', 'dan', 'mod', 'eve'] as $k) $U[$k] = auth_create('gcq' . $k . $tag, $PW, $rUse, 'Gcq ' . ucfirst($k));
$user = fn(string $k) => user_load($U[$k]);
$A = fn(string $k, string $act, array $in = []) => gid_action($user($k), $act, $in);
$gn = fn(string $k) => 'gn_' . $U[$k];
foreach (array_keys($U) as $k) gid_who($user($k));
$ID = 'Pan-' . $tag . 'XQZ';   // Marker: darf nirgends außerhalb der Sichtbarkeitsregeln auftauchen
$PR = 'dey/' . $tag . 'XQZ';

// ---------- Einwilligung ----------
t(err(fn() => $A('ann', 'queer_save', ['queer' => json_encode(['pronouns' => $PR, 'identity' => $ID])]), '/einwilligen/') && !$one($nx, 'SELECT 1 FROM gc_queer WHERE vrc_id = ?', [$gn('ann')]), 'ohne Einwilligung wird nichts gespeichert (' . $engine . ')');
$q = $A('ann', 'queer_get')['queer'];
t($q['consent'] === false && $q['pronouns'] === '' && str_contains($q['consent_text'], 'Art. 9 DSGVO') && in_array('they/them', $q['hints'], true), 'Standard: keine Einwilligung, leer, Erklärung (Art. 9) und Pronomen-Vorschläge');
t($A('ann', 'queer_consent', ['on' => '1'])['queer']['consent'] === true && (int)$one($nx, "SELECT COUNT(*) FROM gc_queer_log WHERE vrc_id = ? AND action = 'grant'", [$gn('ann')]) === 1, 'Einwilligung wird protokolliert');
$A('ann', 'queer_consent', ['on' => '1']);
t((int)$one($nx, 'SELECT COUNT(*) FROM gc_queer_log WHERE vrc_id = ?', [$gn('ann')]) === 1, 'doppelt einwilligen protokolliert nicht doppelt');
$r = $A('ann', 'queer_save', ['queer' => json_encode(['pronouns' => $PR, 'identity' => $ID, 'vis_pronouns' => 'members', 'vis_identity' => 'friends'])])['queer'];
t($r['pronouns'] === $PR && $r['identity'] === $ID && $r['vis_pronouns'] === 'members' && $r['vis_identity'] === 'friends', 'Angaben speichern (frei wählbar), Sichtbarkeit je Feld');
$r = $A('ann', 'queer_save', ['queer' => json_encode(['pronouns' => 'x', 'identity' => 'y', 'vis_pronouns' => 'jeder', 'vis_identity' => '<b>'])])['queer'];
t($r['vis_pronouns'] === 'private' && $r['vis_identity'] === 'private', 'ungültige Sichtbarkeit → privat (Standard sicher)');
$A('ann', 'queer_save', ['queer' => json_encode(['pronouns' => $PR, 'identity' => $ID, 'vis_pronouns' => 'members', 'vis_identity' => 'friends'])]);
t(mb_strlen($A('ann', 'queer_save', ['queer' => json_encode(['pronouns' => str_repeat('a', 200), 'identity' => str_repeat('b', 200)])])['queer']['pronouns']) === 40, 'Länge begrenzt');
$A('ann', 'queer_save', ['queer' => json_encode(['pronouns' => $PR, 'identity' => $ID, 'vis_pronouns' => 'members', 'vis_identity' => 'friends'])]);

// ---------- Sichtbarkeit je Stufe ----------
$v = $A('bob', 'queer_view', ['id' => $gn('ann')])['queer'];
t($v['pronouns'] === $PR && $v['identity'] === '', 'Fremde (angemeldet): „alle Angemeldeten“ ja, „Freunde“ nein');
$A('bob', 'follow', ['id' => $gn('ann'), 'on' => '1']);
t($A('bob', 'queer_view', ['id' => $gn('ann')])['queer']['identity'] === '', 'einseitiges Folgen ist keine Freundschaft');
$A('ann', 'follow', ['id' => $gn('bob'), 'on' => '1']);
$v = $A('bob', 'queer_view', ['id' => $gn('ann')])['queer'];
t($v['pronouns'] === $PR && $v['identity'] === $ID, 'Freunde (gegenseitiges Folgen) sehen auch „Freunde“-Felder');
$A('ann', 'queer_save', ['queer' => json_encode(['pronouns' => $PR, 'identity' => $ID, 'vis_pronouns' => 'private', 'vis_identity' => 'private'])]);
$v = $A('bob', 'queer_view', ['id' => $gn('ann')])['queer'];
t($v['pronouns'] === '' && $v['identity'] === '' && $A('ann', 'queer_view', ['id' => $gn('ann')])['queer']['identity'] === $ID, 'privat: nur ich sehe es');
$A('ann', 'queer_save', ['queer' => json_encode(['pronouns' => $PR, 'identity' => $ID, 'vis_pronouns' => 'members', 'vis_identity' => 'members'])]);
t($A('dan', 'queer_view', ['id' => $gn('ann')])['queer']['identity'] === $ID, '„alle Angemeldeten“ zeigt beide Felder');
// Entscheidung Lead 2026-12-19: Angaben gesperrter/gebannter Personen sind für andere ausgeblendet (die eigenen bleiben)
$annWho = gid_who($user('ann'));
$nx->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$gn('ann')]);
$v = $A('dan', 'queer_view', ['id' => $gn('ann')])['queer'];
t($v['pronouns'] === '' && $v['identity'] === '' && gq_view($annWho, $gn('ann'))['identity'] === $ID, 'gebannte Person: andere sehen keine Angaben, sie selbst schon');
$nx->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$gn('ann')]);
$nx->prepare('DELETE FROM comm_sanctions WHERE vrc_id = ?')->execute([$gn('ann')]);
$nx->prepare('INSERT INTO comm_sanctions (vrc_id, mute_until, banned, note, by_id, at) VALUES (?, ?, 0, ?, ?, ?)')->execute([$gn('ann'), time() + 3600, 'Test', 'mod', time()]);
t($A('dan', 'queer_view', ['id' => $gn('ann')])['queer']['identity'] === '', 'gesperrte Person (Community-Auszeit): Angaben ausgeblendet');
$nx->prepare('DELETE FROM comm_sanctions WHERE vrc_id = ?')->execute([$gn('ann')]);
t($A('dan', 'queer_view', ['id' => $gn('ann')])['queer']['identity'] === $ID, 'nach Ende der Sperre wieder sichtbar');
$A('ann', 'block', ['id' => $gn('dan'), 'on' => '1']);
t(err(fn() => $A('dan', 'queer_view', ['id' => $gn('ann')]), '/Nicht verfügbar/'), 'Blockierte sehen nichts (Fehler wie beim Profil)');
t($A('cat', 'queer_view', ['id' => $gn('bob')])['queer']['pronouns'] === '', 'Person ohne Einwilligung/Angaben: leer, ohne Hinweis auf versteckte Felder');

// ---------- nirgends sonst ----------
$blob = json_encode([$A('bob', 'profile', ['id' => $gn('ann')]), $A('bob', 'feed', ['q' => 'XQZ']), $A('bob', 'trends'), $A('ann', 'profile')]);
t(!str_contains($blob, 'XQZ'), 'weder Profil noch Feed/Suche/Trends enthalten die Angaben');
t(!$one($nx, "SELECT 1 FROM comm_profiles WHERE pronouns LIKE '%XQZ%' OR facts LIKE '%XQZ%' OR bio LIKE '%XQZ%'"), 'nicht in comm_profiles (Profil, Federation, APIs lesen nur dort)');
$leak = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    $p = (string)$f; $rel = substr($p, strlen($root) + 1);
    if (!str_ends_with($p, '.php') || str_starts_with($rel, '.claude/') || str_starts_with($rel, 'tools/tests/') || str_starts_with($rel, 'data/') || str_starts_with($rel, 'vendor/')) continue;
    $src = file_get_contents($p);
    if (str_contains($src, 'gc_queer') || str_contains($src, 'gcqueer.php')) $leak[] = $rel;
}
sort($leak);
t($leak === ['inc/modules/clubs.php', 'inc/modules/gcqueer.php', 'inc/modules/ghostid.php', 'inc/modules/konto_loeschen.php', 'inc/modules/me.php', 'inc/modules/nexuscomm.php', 'inc/modules/rooms.php'], 'nur Community-Kern, Export und Löschung greifen darauf zu – nie siteapi/webapi/MCP/Bot/Suche/Föderation (' . implode(', ', $leak) . ')');

// ---------- nie föderieren (ActivityPub der GhostCommunity, GhostNode-Föderation) ----------
t(GQ_FEDERATE === false, 'GQ_FEDERATE ist false – LGBTQIA+-Angaben werden nie föderiert');
$fedSrc = '';
foreach (['ap.php', 'fed.php', 'inc/modules/activitypub.php', 'inc/modules/federation.php'] as $f) if (is_file($root . '/' . $f)) $fedSrc .= file_get_contents($root . '/' . $f);
foreach (glob($root . '/inc/modules/*{fed,activitypub,ap_}*.php', GLOB_BRACE) ?: [] as $f) $fedSrc .= file_get_contents($f);
t($fedSrc !== '' && !preg_match('/gc_queer|gcqueer|\bgq_[a-z_]+\s*\(/', $fedSrc), 'Föderations-Code (ActivityPub/fed) liest nie gc_queer oder gq_*()');
$calls = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    $p = (string)$f; $rel = substr($p, strlen($root) + 1);
    if (!str_ends_with($p, '.php') || str_starts_with($rel, '.claude/') || str_starts_with($rel, 'tools/tests/') || str_starts_with($rel, 'data/') || str_starts_with($rel, 'vendor/')) continue;
    if (preg_match('/\bgq_(view|own|row|export_user|ids|adopt|current_owner)\s*\(/', file_get_contents($p))) $calls[] = $rel;
}
sort($calls);
t($calls === ['inc/modules/gcqueer.php', 'inc/modules/ghostid.php', 'inc/modules/me.php'], 'Lesefunktionen gq_*() nur im Modul, in gid_action und im eigenen Export (' . implode(', ', $calls) . ')');

// ---------- Ansicht als Rolle, veraltete Kennungen ----------
$pv = $user('eve'); $pv['preview'] = 1;
t(err(fn() => gid_action($pv, 'queer_consent', ['on' => '1']), '/Ansicht als Rolle/') && !$one($nx, 'SELECT 1 FROM gc_queer WHERE vrc_id = ?', [$gn('eve')]), 'keine Einwilligung während „Ansicht als Rolle“');
$old = 'usr_' . substr(bin2hex(random_bytes(16)), 0, 8) . '-0000-4000-8000-' . substr(bin2hex(random_bytes(8)), 0, 12);
$nx->prepare("INSERT INTO gc_queer (vrc_id, pronouns, identity, vis_pronouns, vis_identity, consent_at, consent_ver, updated) VALUES (?, 'alt', ?, 'members', 'members', 1, '1', 1)")->execute([$old, $ID . 'alt']);
t($A('bob', 'queer_view', ['id' => $old])['queer']['identity'] === '', 'Angaben unter einer Kennung ohne aktuelles Konto (VRChat getrennt) sieht niemand');
set_setting('vrc_last_' . $U['eve'], $old);
$q = $A('eve', 'queer_get')['queer'];
t($q['consent'] === true && $q['identity'] === $ID . 'alt' && !$one($nx, 'SELECT 1 FROM gc_queer WHERE vrc_id = ?', [$old]), 'frühere Kennung derselben Person: Angaben wandern zur aktuellen (Widerruf bleibt möglich)');
$A('eve', 'queer_consent', ['on' => '0']);
t(!$one($nx, 'SELECT 1 FROM gc_queer WHERE vrc_id IN (?, ?)', [$old, $gn('eve')]), 'Widerruf löscht unter allen Kennungen');

// ---------- Export und Löschung ----------
$ex = me_export($user('ann'));
t(isset($ex['lgbtqia']) && ($ex['lgbtqia']['data'][0]['identity'] ?? '') === $ID && count($ex['lgbtqia']['consent_log']) === 1 && !str_contains(json_encode($ex['lgbtqia']['consent_log']), 'XQZ'), 'eigener Datenexport enthält die Angaben; Einwilligungsprotokoll ohne Inhalt');
$exb = me_export($user('bob'));
t(!str_contains(json_encode($exb), 'XQZ'), 'Export einer anderen Person enthält nichts davon');
$A('cat', 'queer_consent', ['on' => '1']);
$A('cat', 'queer_save', ['queer' => json_encode(['pronouns' => 'ey', 'identity' => $ID . 'cat', 'vis_pronouns' => 'members'])]);
t(($A('cat', 'queer_consent', ['on' => '0'])['queer']['consent']) === false && !$one($nx, 'SELECT 1 FROM gc_queer WHERE vrc_id = ?', [$gn('cat')]) && $A('cat', 'queer_get')['queer']['identity'] === '', 'Widerruf löscht die Angaben sofort');
t($A('bob', 'queer_view', ['id' => $gn('cat')])['queer']['pronouns'] === '' && (int)$one($nx, "SELECT COUNT(*) FROM gc_queer_log WHERE vrc_id = ? AND action = 'revoke'", [$gn('cat')]) === 1, 'nach Widerruf sieht niemand etwas; Widerruf protokolliert');
t(err(fn() => $A('cat', 'queer_save', ['queer' => json_encode(['identity' => 'neu'])]), '/einwilligen/'), 'nach Widerruf wieder nichts speicherbar');
$A('dan', 'queer_consent', ['on' => '1']); $A('dan', 'queer_save', ['queer' => json_encode(['identity' => 'weg-' . $tag])]);
gid_forget_user((int)$U['dan']);
t(!$one($nx, 'SELECT 1 FROM gc_queer WHERE vrc_id = ?', [$gn('dan')]) && !$one($nx, 'SELECT 1 FROM gc_queer_log WHERE vrc_id = ?', [$gn('dan')]), 'Kontolöschung löscht Angaben und Protokoll');

// ---------- Safe Space (Clubs) ----------
$mk = fn(string $k, array $d) => $A($k, 'club_create', ['data' => json_encode($d)]);
t(err(fn() => $mk('ann', ['name' => 'Regenbogen ' . $tag, 'slug' => 'rb' . $tag, 'safe_space' => 1, 'rules' => '']), '/Regeln/'), 'Safe Space braucht Regeln');
$c1 = $mk('ann', ['name' => 'Regenbogen ' . $tag, 'slug' => 'rb' . $tag, 'safe_space' => 1, 'rules' => 'Kein Hass, kein Outing, Respekt.', 'listed' => 1]);
$c2 = $mk('ann', ['name' => 'Normal ' . $tag, 'slug' => 'no' . $tag, 'listed' => 1]);
t($c1['club']['safe_space'] === true && $c2['club']['safe_space'] === false, 'Club-Einstellung Safe Space (nur wenn gesetzt)');
$all = array_column($A('bob', 'club_list', ['data' => '{}'])['items'], 'slug');
$safe = $A('bob', 'club_list', ['data' => json_encode(['safe' => 1])]);
t(in_array('no' . $tag, $all, true) && in_array('rb' . $tag, $all, true) && array_column($safe['items'], 'slug') === ['rb' . $tag] && str_contains($safe['safe_note'], 'Safe Space'), 'Club-Liste: Filter „Safe Space“');
t(err(fn() => $A('bob', 'club_update', ['data' => json_encode(['club' => 'no' . $tag, 'safe_space' => 1, 'rules' => 'zehn Zeichen +'])])), 'nur die Club-Leitung ändert Safe Space');
$u = $A('ann', 'club_update', ['data' => json_encode(['club' => 'no' . $tag, 'safe_space' => 1, 'rules' => 'Respekt für alle hier.'])]);
t($u['club']['safe_space'] === true, 'Leitung kann Safe Space nachträglich setzen');
$u = $A('ann', 'club_update', ['data' => json_encode(['club' => 'no' . $tag, 'name' => 'Normal ' . $tag . '!'])]);
t($u['club']['safe_space'] === true, 'andere Änderung lässt Safe Space unverändert');

// ---------- Pride (Event-Kalender) ----------
$ev = fn(string $slug, string $title, array $x) => $A('ann', 'club_event_save', ['data' => json_encode(['club' => $slug, 'title' => $title, 'starts' => time() + 86400, 'ends' => time() + 90000, 'descr' => '', 'place' => 'GhostNode'] + $x)]);
$e1 = $ev('rb' . $tag, 'Pride-Abend ' . $tag, ['pride' => 1]); $e2 = $ev('rb' . $tag, 'Spieleabend ' . $tag, []);
$cal = $A('bob', 'club_calendar', ['data' => json_encode(['days' => 30])])['items'];
$pr = $A('bob', 'club_calendar', ['data' => json_encode(['days' => 30, 'pride' => 1])])['items'];
t(count($cal) >= 2 && count($pr) === 1 && $pr[0]['title'] === 'Pride-Abend ' . $tag && $pr[0]['pride'] === true, 'Kalender: Tag „Pride“ und Filter');
$eid2 = (int)$one($nx, 'SELECT id FROM club_events WHERE title = ?', ['Spieleabend ' . $tag]);
$A('ann', 'club_event_save', ['data' => json_encode(['club' => 'rb' . $tag, 'id' => $eid2, 'title' => 'Spieleabend ' . $tag, 'starts' => time() + 86400, 'ends' => time() + 90000, 'pride' => 1])]);
t(count($A('bob', 'club_calendar', ['data' => json_encode(['days' => 30, 'pride' => 1])])['items']) === 2, 'Event nachträglich als Pride markieren');
$A('ann', 'club_event_save', ['data' => json_encode(['club' => 'rb' . $tag, 'id' => $eid2, 'title' => 'Spieleabend ' . $tag, 'starts' => time() + 86400, 'ends' => time() + 90000])]);
t(count($A('bob', 'club_calendar', ['data' => json_encode(['days' => 30, 'pride' => 1])])['items']) === 2, 'ohne Feld „pride“ bleibt die Markierung');
t(count($A('bob', 'club_calendar', ['data' => json_encode(['days' => 30, 'safe' => 1])])['items']) === 2, 'Kalender auch nach Safe-Space-Clubs filterbar');

// ---------- Melden mit Vorrang ----------
$p1 = (int)$A('ann', 'post', ['text' => 'Beitrag Eins ' . $tag])['post']['id'];
$p2 = (int)$A('ann', 'post', ['text' => 'Beitrag Zwei ' . $tag])['post']['id'];
$p3 = (int)$A('ann', 'post', ['text' => 'Beitrag Drei ' . $tag])['post']['id'];
$A('bob', 'report', ['id' => $p1, 'reason' => 'Spam']);
$A('bob', 'report', ['id' => $p2, 'reason' => '', 'category' => 'hate_queer']);
$A('bob', 'report', ['id' => $p3, 'reason' => GQ_REPORT_HATE_LABEL]);
$mod = gid_who($user('mod')); $mod['_mod'] = true;
$qq = nc_mod_queue($mod)['reports'];
$ours = array_values(array_filter($qq, fn($r) => in_array((int)$r['post_id'], [$p1, $p2, $p3], true)));
t(count($ours) === 3 && (int)$ours[0]['prio'] === 1 && (int)$ours[1]['prio'] === 1 && (int)$ours[2]['prio'] === 0 && (int)$ours[2]['post_id'] === $p1, 'Meldungen „Hass gegen queere oder Furry-Menschen“ stehen oben (obwohl später gemeldet)');
t((int)$ours[0]['post_id'] === $p2 && str_starts_with($ours[0]['reason'], GQ_REPORT_HATE_LABEL), 'Kategorie hate_queer setzt den Grundtext; innerhalb der Vorrang-Gruppe nach Alter');
$A('cat', 'report', ['id' => $p1, 'reason' => 'noch was', 'category' => 'hate_queer']);
$A('bob', 'report', ['id' => $p1, 'reason' => 'Spam', 'category' => 'hate_queer']);
t((int)$one($nx, "SELECT prio FROM comm_reports WHERE post_id = ? AND reporter = ?", [$p1, $gn('bob')]) === 1, 'bestehende Meldung wird bei neuem Grund hochgestuft');
t(err(fn() => $A('bob', 'report', ['id' => $p1, 'reason' => 'Spam']) ) === false, 'doppelte Meldung bleibt harmlos');
t(err(fn() => $A('cat', 'report', ['id' => $p2, 'reason' => '']), '/Grund/'), 'leerer Grund ohne Kategorie wird abgelehnt');
$ps = [];
for ($i = 0; $i < GQ_PRIO_PER_DAY + 1; $i++) { $ps[] = $pid = (int)$A(['ann', 'bob', 'cat', 'eve'][$i % 4], 'post', ['text' => 'Bremse ' . $i . ' ' . $tag])['post']['id']; $A('mod', 'report', ['id' => $pid, 'reason' => '', 'category' => 'hate_queer']); }
$pr = array_map(fn($x) => (int)$one($nx, 'SELECT prio FROM comm_reports WHERE post_id = ? AND reporter = ?', [$x, $gn('mod')]), $ps);
t(array_sum($pr) === GQ_PRIO_PER_DAY && end($pr) === 0, 'Bremse: höchstens ' . GQ_PRIO_PER_DAY . ' offene Vorrang-Meldungen je Person und Tag, danach normale Reihenfolge (Meldung bleibt)');

echo "\n$n Tests, $fails fehlgeschlagen ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
