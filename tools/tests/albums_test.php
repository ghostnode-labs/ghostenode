<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für 9.9 📸 Foto-Alben (inc/modules/albums.php, nexusalbum.php) – nur Testkonten, nur Attrappen-Chiffretext.
 *   php tools/tests/albums_test.php           (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/albums_test.php    (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Prüft: Migration 25, Arten (Freunde/Club/Event-Foto-Wand), Rechte (nur Mitglieder lesen, Entfernte nicht mehr), Epoche ändert sich beim
 * Entfernen, Server speichert nur den übergebenen Chiffretext, Grenzen (Dateigröße, Kontingent, Fenster der Foto-Wand), Not-Aus, nie 18+-Clubs,
 * Moderation durch die Event-Leitung, nachprüfbares Melden (Ed25519 über sha256 des Bildes), Löschen (Album, Bild, Konto), Export.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnalbums-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/albums.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (NcError | NxError $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = al_db();
if (db_is_mysql()) foreach (['album_albums', 'album_members', 'album_photos', 'album_reports', 'clubs', 'club_members', 'club_events', 'club_rsvp', 'nexus_accounts', 'chat_devices', 'comm_sanctions', 'accounts'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) { /* neu */ } }
foreach (['album_quota_mb', 'album_max_mb', 'discord_nsfw_off'] as $k) set_setting($k, '');

t(count(array_intersect(['album_albums', 'album_members', 'album_photos', 'album_reports'], db_tables(nc_db()))) === 4, 'Migration 25: 4 Tabellen (' . $engine . ')');

$u = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-444444444444';
$A = $u('a'); $B = $u('b'); $C = $u('c'); $D = $u('d'); $E = $u('e'); $F = $u('f');
$KEYS = [];
foreach ([$A => 'Anna', $B => 'Ben', $C => 'Cleo', $D => 'Dora', $E => 'Emil', $F => 'Fritz'] as $id => $nm) {
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$id, $nm, time(), time()]);
    $kp = sodium_crypto_sign_keypair(); $KEYS[$id] = ['sk' => sodium_crypto_sign_secretkey($kp), 'pk' => sodium_crypto_sign_publickey($kp), 'dev' => bin2hex(random_bytes(8))];
    $db->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")->execute([$KEYS[$id]['dev'], $id, base64_encode($KEYS[$id]['pk']), time(), time()]);
}
$w = fn(string $id, bool $mod = false) => ['vrc_id' => $id, '_mod' => $mod, '_nsfw' => false];
$mod18 = ['_nsfw' => true] + $w($F, true);   // Community-Moderation mit wirksamem Verified 18+
$ct = fn(int $len = 300) => random_bytes($len);
/** Attrappe der App: Chiffretext hochladen (der Inhalt ist für den Server undurchsichtig) */
$put = function (string $who, int $album, ?string $bin = null, ?string $epoch = null) use ($w, $KEYS, $ct) {
    $epoch = $epoch ?? al_members($w($who), $album)['epoch'];
    $bin = $bin ?? $ct();
    return al_put($w($who), $album, ['pid' => bin2hex(random_bytes(16)), 'kid' => bin2hex(random_bytes(8)), 'epoch' => $epoch, 'dev' => $KEYS[$who]['dev'], 'ct' => base64_encode($bin), 'meta' => base64_encode(random_bytes(60))]);
};

// ---------- Freunde-Album ----------
$r = al_create($w($A), ['name' => 'Sommer-Treffen', 'kind' => 'friends', 'members' => [$B, $C, 'usr_unbekannt']]);
$alb = (int)$r['id'];
$m0 = al_members($w($A), $alb);
t(array_column($m0['members'], 'vrc_id') === [$A] && $m0['pending'] === [$B, $C], 'Einladungen sind offen – noch keine Mitglieder, keine Schlüssel (Prüfbefund M5)');
t(err(fn() => al_photos($w($B), $alb), 'Nur für Mitglieder'), 'Eingeladen, aber nicht angenommen → kein Zugriff');
$inv = al_list($w($B))['invites'];
t(count($inv) === 1 && $inv[0]['id'] === $alb && $inv[0]['owner_name'] === 'Anna', 'Liste zeigt die offene Einladung mit Besitzerin');
$g0 = $m0['gen'];
al_accept($w($B), $alb, true); al_accept($w($C), $alb, true);
t(err(fn() => al_accept($w($D), $alb, true), 'Keine Einladung'), 'Annehmen nur mit Einladung');
$m = al_members($w($A), $alb);
t($m['gen'] > $g0 && $m['epoch'] !== $m0['epoch'], 'Annehmen ändert die Liste → neue Generation und Epoche');
t(array_column($m['members'], 'vrc_id') === [$A, $B, $C] && count($m['members'][0]['devices']) === 1 && $m['members'][1]['name'] === 'Ben', 'Freunde-Album: Besitzerin + 2 Eingeladene (Unbekannte übersprungen), Geräte + Namen');
t(err(fn() => al_members($w($D), $alb), 'Nur für Mitglieder') && err(fn() => al_photos($w($D), $alb), 'Nur für Mitglieder'), 'Nicht-Mitglied sieht weder Mitglieder noch Bilder');
t(err(fn() => al_invite($w($B), $alb, $D), 'Nur die Besitzerin'), 'Nur die Besitzerin lädt ein');
$secret = "\x89PNG-CIPHERTEXT-" . random_bytes(200);
$p1 = $put($B, $alb, $secret);
$row = al_photo_row($alb, (int)$p1['id']);
t(file_get_contents(al_file((int)$p1['id'])) === $secret && strlen($row['meta']) > 20 && $row['size'] === strlen($secret), 'Server speichert genau den Chiffretext + Größe (nichts anderes)');
t(al_get($w($C), $alb, (int)$p1['id']) === $secret, 'Mitglied lädt den Chiffretext');
t(err(fn() => al_get($w($D), $alb, (int)$p1['id']), 'Nur für Mitglieder'), 'Nicht-Mitglied lädt nichts');
$ep1 = al_members($w($A), $alb)['epoch'];
t(err(fn() => $put($A, $alb, null, str_repeat('0', 32)), 'epoch'), 'Falsche Epoche wird abgelehnt');
// Mitglied entfernen → Epoche neu, Entfernte liest nichts mehr
al_remove($w($A), $alb, $C);
$ep2 = al_members($w($A), $alb)['epoch'];
t($ep1 !== $ep2, 'Mitglied entfernt → neue Epoche (neuer Schlüssel für neue Bilder)');
t(err(fn() => $put($A, $alb, null, $ep1), 'epoch'), 'Hochladen mit alter Epoche abgelehnt');
t(err(fn() => al_get($w($C), $alb, (int)$p1['id']), 'Nur für Mitglieder') && err(fn() => al_photos($w($C), $alb)), 'Entferntes Mitglied lädt keinen Chiffretext mehr');
// wieder einladen + entfernen ergibt nie wieder dieselbe Epoche (Zähler gen)
al_invite($w($A), $alb, $C); al_accept($w($C), $alb, true); $ep3 = al_members($w($A), $alb)['epoch']; al_remove($w($A), $alb, $C);
t($ep3 !== $ep1 && al_members($w($A), $alb)['epoch'] !== $ep2, 'Gleiche Mitglieder nach Entfernen ≠ alte Epoche (Zähler)');
t(err(fn() => al_remove($w($B), $alb, $A), 'Besitzer'), 'Nur die Besitzerin entfernt andere');
t(al_remove($w($B), $alb, $B)['msg'] === 'Album verlassen.' && err(fn() => al_photos($w($B), $alb)), 'Mitglied kann austreten');
al_invite($w($A), $alb, $B); al_accept($w($B), $alb, true);

// ---------- Grenzen ----------
t(err(fn() => al_put($w($A), $alb, ['pid' => 'x', 'kid' => 'y', 'epoch' => '', 'dev' => '', 'ct' => '', 'meta' => '']), 'Ungültig'), 'Ungültige Felder abgelehnt');
t(err(fn() => al_put($w($A), $alb, ['pid' => bin2hex(random_bytes(16)), 'kid' => bin2hex(random_bytes(8)), 'epoch' => al_members($w($A), $alb)['epoch'], 'dev' => $KEYS[$B]['dev'], 'ct' => base64_encode($ct()), 'meta' => base64_encode('xxxxxxxxxxxxxxxxxxxxxxxxxxx')]), 'Unbekanntes Gerät'), 'Fremdes Gerät abgelehnt');
set_setting('album_max_mb', '1');
t(err(fn() => $put($A, $alb, random_bytes(1048576 + 10)), 'zu groß'), 'Dateigröße begrenzt (album_max_mb)');
set_setting('album_max_mb', '');
set_setting('album_quota_mb', '1');
$put($A, $alb, random_bytes(700000));
t(err(fn() => $put($A, $alb, random_bytes(400000)), 'Kontingent'), 'Kontingent je Konto (album_quota_mb ohne verbundene GhostID)');
$L = al_list($w($A));
t($L['quota']['limit'] === 1048576 && $L['quota']['used'] >= 700000 && $L['albums'][0]['id'] === $alb && $L['albums'][0]['mine'], 'Liste: Alben + Kontingent');
set_setting('album_quota_mb', '');
set_setting('discord_nsfw_off', '1');
t(err(fn() => $put($A, $alb), 'Not-Aus'), 'Not-Aus sperrt neue Bilder');
set_setting('discord_nsfw_off', '');

// ---------- Bild löschen ----------
$p2 = $put($A, $alb);
t(err(fn() => al_photo_delete($w($B), $alb, (int)$p2['id']), 'Nur eigene'), 'Mitglied löscht keine fremden Bilder');
$p3 = $put($B, $alb);
t(al_photo_delete($w($B), $alb, (int)$p3['id'])['ok'] && !is_file(al_file((int)$p3['id'])), 'Eigenes Bild löschen entfernt die Datei');
t(al_photo_delete($w($A), $alb, (int)$p2['id'])['ok'], 'Besitzerin löscht jedes Bild');

// ---------- Melden (nachprüfbar, ohne Schlüssel) ----------
$plain = "\x89PNG\r\n\x1a\n" . random_bytes(500);
$p4 = $put($A, $alb);
$prow = al_photo_row($alb, (int)$p4['id']);
$ts = $prow['created'] * 1000 + 5;
$sig = base64_encode(sodium_crypto_sign_detached(al_report_payload($alb, $prow['pid'], $ts, hash('sha256', $plain)), $KEYS[$A]['sk']));
t(err(fn() => al_report($w($B), $alb, ['photo' => $p4['id'], 'plain' => base64_encode($plain . 'x'), 'ts' => $ts, 'rsig' => $sig, 'reason' => 'beleidigend']), 'Signatur'), 'Melden: verändertes Bild → Signatur ungültig');
t(err(fn() => al_report($w($B), $alb, ['photo' => $p4['id'], 'plain' => base64_encode($plain), 'ts' => $ts, 'rsig' => $sig, 'reason' => '']), 'Grund'), 'Melden braucht einen Grund');
t(err(fn() => al_report($w($A), $alb, ['photo' => $p4['id'], 'plain' => base64_encode($plain), 'ts' => $ts, 'rsig' => $sig, 'reason' => 'x']), 'Eigene'), 'Eigene Bilder nicht meldbar');
$rep = al_report($w($B), $alb, ['photo' => $p4['id'], 'plain' => base64_encode($plain), 'ts' => $ts, 'rsig' => $sig, 'reason' => 'beleidigend']);
t($rep['verified'] === true, 'Melden: Signatur der Autorin über sha256(Bild) bestätigt');
t(al_report($w($B), $alb, ['photo' => $p4['id'], 'plain' => base64_encode($plain), 'ts' => $ts, 'rsig' => $sig, 'reason' => 'x'])['msg'] === 'Schon gemeldet.', 'Doppelte Meldung zählt einmal');
t(al_used($B) >= strlen($plain), 'Beweisbild zählt zum Kontingent der meldenden Person, solange offen (L2)');
t(!al_reports($w($A), $alb)['items'], 'Die gemeldete Person sieht Meldungen über sich nicht, auch nicht als Besitzerin des Albums');
$reps = al_reports($w($F, true), $alb)['items'];
t(count($reps) === 1 && $reps[0]['sha'] === hash('sha256', $plain) && $reps[0]['mime'] === 'image/png' && $reps[0]['image'] && !$reps[0]['gone'], 'Moderation sieht die Meldung (Hash, Art, Bild vorhanden)');
t(err(fn() => al_reports($w($B), $alb), 'Leitung') && err(fn() => al_report_image($w($B), $reps[0]['id']), 'Leitung'), 'Mitglieder sehen Meldungen nicht');
t(err(fn() => al_report_image($w($A), $reps[0]['id']), 'Meldung nicht gefunden') && err(fn() => al_report_resolve($w($A), $reps[0]['id'], 'keep'), 'Meldung nicht gefunden'), 'Gemeldete Person kann die Meldung über sich weder ansehen noch erledigen');
t(al_report_image($mod18, $reps[0]['id'])[1] === $plain && err(fn() => al_report_image($w($F, true), $reps[0]['id']), 'Verified 18+'), 'Beweisbild für die Community-Moderation nur mit wirksamem Verified 18+');
t(err(fn() => al_reports($w($F), 0), 'Moderation') && count(al_reports($w($F, true), 0)['items']) >= 1, 'Alle Meldungen nur für die Community-Moderation');
al_report_resolve($w($F, true), $reps[0]['id'], 'delete');
t(err(fn() => al_photo_row($alb, (int)$p4['id'])) && !al_reports($w($F, true), $alb)['items'], 'Meldung erledigt: Bild gelöscht');
t(!is_file(al_file($reps[0]['id'], 'r')) && err(fn() => al_report_image($mod18, $reps[0]['id']), 'nicht mehr'), 'Beweisbild nach „löschen“ sofort weg (L1)');
t(al_report($w($B), $alb, ['photo' => $p4['id'], 'plain' => base64_encode($plain), 'ts' => $ts, 'rsig' => $sig, 'reason' => 'nochmal'])['msg'] === 'Schon gemeldet.' && !al_reports($w($F, true), $alb)['items'], 'Gelöschtes Bild lässt sich nicht erneut melden');
// „bleibt“: Beweis noch 30 Tage, dann weg; dieselbe Person meldet dasselbe Bild nie zweimal
$p5 = $put($A, $alb); $r5 = al_photo_row($alb, (int)$p5['id']); $ts5 = $r5['created'] * 1000;
$sig5 = base64_encode(sodium_crypto_sign_detached(al_report_payload($alb, $r5['pid'], $ts5, hash('sha256', $plain)), $KEYS[$A]['sk']));
al_report($w($B), $alb, ['photo' => $p5['id'], 'plain' => base64_encode($plain), 'ts' => $ts5, 'rsig' => $sig5, 'reason' => 'x']);
$rk = al_reports($w($F, true), $alb)['items'][0]['id'];
al_report_resolve($w($F, true), $rk, 'keep');
t(al_report($w($B), $alb, ['photo' => $p5['id'], 'plain' => base64_encode($plain), 'ts' => $ts5, 'rsig' => $sig5, 'reason' => 'nochmal'])['msg'] === 'Schon gemeldet.', 'Je Konto und Bild nur eine Meldung – auch nach dem Erledigen (L2)');
t(is_file(al_file($rk, 'r')) && al_cleanup(time() + 31 * 86400) >= 1 && !is_file(al_file($rk, 'r')), 'Beweisbild nach „bleibt“ 30 Tage, dann gelöscht (L1)');
// Meldung durch die Leitung bearbeitet, wenn sie nicht selbst gemeldet ist
$pb = $put($B, $alb); $rb = al_photo_row($alb, (int)$pb['id']); $tb = $rb['created'] * 1000;
al_report($w($C), $alb, ['photo' => $pb['id'], 'plain' => base64_encode($plain), 'ts' => $tb, 'reason' => 'x', 'rsig' => base64_encode(sodium_crypto_sign_detached(al_report_payload($alb, $rb['pid'], $tb, hash('sha256', $plain)), $KEYS[$B]['sk']))]);
$rl = al_reports($w($A), $alb)['items'];
t(count($rl) === 1 && al_report_image($w($A), $rl[0]['id'])[1] === $plain && al_report_resolve($w($A), $rl[0]['id'], 'delete')['ok'] && !is_file(al_file($rl[0]['id'], 'r')), 'Leitung sieht und erledigt Meldungen über andere');
// Seitenweise Liste + einzelnes Bild
$pg = al_photos($w($A), $alb);
t($pg['more'] === false && $pg['next'] === 0 && al_photo($w($B), $alb, (int)$p5['id'])['item']['pid'] === $r5['pid'], 'Liste mit Seiten-Kennung, einzelnes Bild abrufbar (L7)');

// ---------- Club-Album ----------
$db->prepare("INSERT INTO clubs (slug, name, owner, created, status) VALUES ('fotoclub', 'Fotoclub', ?, ?, 'active')")->execute([$D, time()]);
$club = (int)$db->lastInsertId();
foreach ([[$D, 'owner'], [$E, 'member'], [$F, 'member']] as [$v, $role]) $db->prepare("INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, ?, 'active', ?)")->execute([$club, $v, $role, time()]);
t(err(fn() => al_create($w($E), ['kind' => 'club', 'club' => $club]), 'Club-Leitung'), 'Nur die Club-Leitung legt ein Club-Album an');
$ca = (int)al_create($w($D), ['kind' => 'club', 'club' => $club])['id'];
t(array_column(al_members($w($E), $ca)['members'], 'vrc_id') === [$D, $E, $F], 'Club-Album: Mitglieder = aktive Club-Mitglieder');
$cp = $put($F, $ca);
$epc = al_members($w($D), $ca)['epoch'];
$db->prepare("UPDATE club_members SET status = 'left' WHERE club_id = ? AND vrc_id = ?")->execute([$club, $F]);
t(al_members($w($D), $ca)['epoch'] !== $epc && err(fn() => al_get($w($F), $ca, (int)$cp['id'])), 'Austritt aus dem Club → neue Epoche, kein Zugriff mehr');
t(err(fn() => al_invite($w($D), $ca, $A), 'Club'), 'Club-Album: keine Einzel-Einladungen');
// H1: Austritt und Wiedereintritt – die Generation steigt jedes Mal, die Epoche kehrt nie zurück
$seen = [al_members($w($D), $ca)['epoch']]; $gens = [al_members($w($D), $ca)['gen']];
foreach (['active', 'left', 'active', 'left'] as $stt) { $db->prepare('UPDATE club_members SET status = ? WHERE club_id = ? AND vrc_id = ?')->execute([$stt, $club, $F]); $mm = al_members($w($D), $ca); $seen[] = $mm['epoch']; $gens[] = $mm['gen']; }
t(count(array_unique($seen)) === count($seen) && $gens === array_values(array_unique($gens)) && $gens[4] > $gens[0], 'Club: jede Änderung der Mitglieder → höhere Generation, nie eine frühere Epoche (Prüfbefund H1)');
// M4: Club nachträglich 18+ → Album verschwindet
$db->prepare('UPDATE clubs SET adult = 1 WHERE id = ?')->execute([$club]);
t(err(fn() => al_row($ca), 'nicht gefunden') && err(fn() => al_photos($w($E), $ca), 'nicht gefunden') && err(fn() => $put($D, $ca, null, 'x'), 'nicht gefunden'), 'Club nachträglich 18+ → Album nicht mehr erreichbar (M4)');
$db->prepare('UPDATE clubs SET adult = 0 WHERE id = ?')->execute([$club]);
$db->prepare("INSERT INTO clubs (slug, name, owner, created, status) VALUES ('nachtclub', 'Nachtclub', ?, ?, 'active')")->execute([$D, time()]);
$adultClub = (int)$db->lastInsertId();
$db->prepare("INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, 'owner', 'active', ?)")->execute([$adultClub, $D, time()]);
$db->prepare('UPDATE clubs SET adult = 1 WHERE id = ?')->execute([$adultClub]);
t(err(fn() => al_create($w($D), ['kind' => 'club', 'club' => $adultClub]), 'jugendfrei'), 'Nie 18+: keine Alben für 18+-Clubs');

// ---------- Event-Foto-Wand ----------
$now = time();
$db->prepare("INSERT INTO club_events (club_id, title, starts, ends, created_by, created, status) VALUES (?, 'Sommerfest', ?, ?, ?, ?, 'active')")->execute([$club, $now - 7200, $now - 3600, $D, $now]);
$ev = (int)$db->lastInsertId();
foreach ([[$E, 'going'], [$A, 'going'], [$B, 'maybe']] as [$v, $s]) $db->prepare('INSERT INTO club_rsvp (event_id, vrc_id, status, created) VALUES (?, ?, ?, ?)')->execute([$ev, $v, $s, $now]);
t(err(fn() => al_create($w($E), ['kind' => 'event', 'event' => $ev]), 'Club-Leitung'), 'Foto-Wand: nur die Event-Leitung legt an');
$tg = al_targets($w($D));
t(array_column($tg['clubs'], 'name') === ['Fotoclub'] && array_column($tg['events'], 'title') === ['Sommerfest'] && al_targets($w($E)) === ['clubs' => [], 'events' => []], 'Auswahl: nur Clubs mit mir in der Leitung (ohne 18+) und deren Events');
$ea = al_create($w($D), ['kind' => 'event', 'event' => $ev]);
t(al_targets($w($D))['events'] === [], 'Event mit Foto-Wand nicht mehr in der Auswahl');
$eid = (int)$ea['id'];
t($ea['album']['name'] === '📸 Sommerfest' && $ea['album']['open_until'] === $now - 3600 + 30 * 86400 && $ea['album']['upload'], 'Foto-Wand: Name vom Event, 30 Tage nach dem Ende offen');
t(err(fn() => al_create($w($D), ['kind' => 'event', 'event' => $ev]), 'schon'), 'Je Event höchstens eine Foto-Wand');
t(array_column(al_members($w($A), $eid)['members'], 'vrc_id') === [$A, $D, $E], 'Foto-Wand: Mitglieder = Zusagen + Leitung (nicht „vielleicht“)');
t(err(fn() => al_photos($w($B), $eid), 'Nur für Mitglieder'), '„Vielleicht“ sieht die Foto-Wand nicht');
$ep = $put($A, $eid);
t(al_photo_delete($w($D), $eid, (int)$ep['id'])['ok'], 'Moderation: Event-Leitung löscht fremde Bilder');
t(count(al_list($w($E))['albums']) === 2, 'Liste: Club-Album + Foto-Wand für Club-Mitglied mit Zusage');
$db->prepare('UPDATE club_events SET ends = ? WHERE id = ?')->execute([$now - 31 * 86400, $ev]);
t(err(fn() => $put($A, $eid), 'geschlossen'), 'Foto-Wand nach 30 Tagen geschlossen');
$db->prepare('UPDATE club_events SET starts = ?, ends = ? WHERE id = ?')->execute([$now + 86400, $now + 90000, $ev]);
t(err(fn() => $put($A, $eid), 'öffnet'), 'Foto-Wand öffnet erst mit Beginn des Events');
$db->prepare("UPDATE club_events SET starts = ?, ends = ?, status = 'cancelled' WHERE id = ?")->execute([$now - 7200, $now - 3600, $ev]);
t(err(fn() => $put($A, $eid), 'abgesagt'), 'Abgesagtes Event → Foto-Wand zu (L4)');

// ---------- Löschen ----------
$keep = $put($A, $alb);
t(err(fn() => al_delete($w($B), $alb), 'Nur die Besitzerin'), 'Nur die Besitzerin löscht das Album');
$cnt = (int)$db->query("SELECT COUNT(*) FROM album_photos WHERE album_id = " . $alb . " AND status = 'active'")->fetchColumn();
$d = al_delete($w($A), $alb);
t(str_contains($d['msg'], '(' . $cnt . ' Bilder)') && !is_file(al_file((int)$keep['id'])) && err(fn() => al_row($alb)), 'Album löschen entfernt alle Bilder samt Dateien');
// Konto-Löschung: eigene Alben + eigene Bilder in fremden Alben
$own = (int)al_create($w($E), ['name' => 'Emils Album', 'members' => [$D]])['id']; al_accept($w($D), $own, true);
$eo = $put($E, $own);
$ec = $put($E, $ca);
$ex = al_export_vrc($E);
t(count($ex['albums']) === 1 && count($ex['photos']) === 2 && !isset($ex['photos'][0]['meta']), 'Export: eigene Alben + Bilder (nur Metadaten, kein Chiffretext)');
al_delete_vrc($E);
t(err(fn() => al_row($own)) && !is_file(al_file((int)$eo['id'])) && !is_file(al_file((int)$ec['id'])) && al_row($ca)['id'] === $ca, 'Konto-Löschung: eigene Alben + eigene Bilder weg, fremde Alben bleiben');

// ---------- Schnittstelle ----------
t(err(fn() => al_action($w($A), 'gibtsnicht', []), 'Unbekannt'), 'Unbekannte Aktion');
$lint = shell_exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg(__DIR__ . '/../../nexusalbum.php') . ' 2>&1');
t(str_contains((string)$lint, 'No syntax errors'), 'nexusalbum.php ohne Syntaxfehler');

echo "\n" . ($n - $fails) . '/' . $n . " ok (" . $engine . ")\n";
exit($fails ? 1 : 0);
