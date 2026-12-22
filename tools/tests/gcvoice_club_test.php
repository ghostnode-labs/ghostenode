<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostVoice V1 – Sprachräume für Clubs und Events (clubvoice.php, voice.php): Rechte je Rolle, Austritt, Sperren, neutrale Namen,
 * Event-Fenster, Grenzen, Konten mit und ohne VRChat. Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten, Test-Schlüssel.
 *   php tools/tests/gcvoice_club_test.php      (SQLite)      php tools/ci/my.php tools/tests/gcvoice_club_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngvc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$AUTH = 'test-auth-' . bin2hex(random_bytes(24));
$SYNC = 'test-sync-' . bin2hex(random_bytes(24));
$HOST = 'voice.test.invalid';
foreach (['GN_VOICE_AUTH_SECRET' => $AUTH, 'GN_VOICE_SYNC_SECRET' => $SYNC, 'GN_VOICE_HOST' => $HOST, 'GN_VOICE_KEYS_FILE' => $tmp . '/none.json'] as $k => $v) putenv("$k=$v");
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/voice.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/konto_loeschen.php';
ob_end_flush();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: get_class($e); } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
$tag = bin2hex(random_bytes(3));
$PW = 'Test-Passwort-123!';
auth_create('chefin' . $tag, $PW, 1, 'Chefin');
$role = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $role('VcUse', ['community.use']); $rNo = $role('VcNo', []); $rVAdm = $role('VcAdm', ['community.use', 'voice.admin']);
$P = [];
$mk = function (string $k, int $r, bool $vrc = false) use ($tag, &$P): void {
    $uid = auth_create('vc' . $k . $tag, 'Test-Passwort-123!', $r, 'Name ' . $k);
    $vid = 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5($k . $tag), 8, 12);
    if ($vrc) vrc_save_account($uid, ['id' => $vid, 'displayName' => 'VR ' . $k], ['auth' => 'x']);
    $P[$k] = ['uid' => $uid, 'vid' => $vid, 'id' => $vrc ? $vid : 'gn_' . $uid];
};
$mk('boss', $rUse, true); $mk('mod', $rUse); $mk('gn', $rUse); $mk('vr', $rUse, true); $mk('out', $rUse); $mk('outv', $rUse, true); $mk('noperm', $rNo); $mk('vadm', $rVAdm);
nx_db();
foreach ($P as $p) if ($p['id'] === $p['vid'] || $p['id']) nx_account_ensure($p['id'], 'x', 'Test');
$user = fn(string $k): array => user_load($P[$k]['uid']);
$groups = fn(string $k): array => vo_user_ctx($user($k))['groups'];
$who = fn(string $k): array => ['vrc_id' => $P[$k]['id'], '_gid' => $P[$k]['uid']];
$act = fn(string $k, string $a, array $in) => cl_action($who($k), $a, $in);
$has = fn(string $k, string $g): bool => in_array($g, $groups($k), true);
$anyClub = fn(string $k): array => array_values(preg_grep('/^gn_(club|ev)_/', $groups($k)));

$cdb = cl_db();
if (db_is_mysql()) foreach (['clubs', 'club_members', 'club_events', 'club_rsvp', 'club_bans', 'club_voice', 'club_voice_rooms'] as $tb) $cdb->exec('DELETE FROM ' . $tb);
$mkclub = function (string $name, array $set = []) use ($cdb, $tag, $P): int {
    $cdb->prepare("INSERT INTO clubs (slug, name, owner, created) VALUES (?, ?, ?, ?)")->execute([strtolower(preg_replace('/\W+/', '', $name)) . $tag, $name, $P['boss']['id'], time()]);
    $id = (int)$cdb->lastInsertId();
    foreach ($set as $k => $v) $cdb->prepare("UPDATE clubs SET $k = ? WHERE id = ?")->execute([$v, $id]);
    return $id;
};
$member = function (int $c, string $k, string $r = 'member', string $st = 'active') use ($cdb, $P): void {
    $cdb->prepare('INSERT OR REPLACE INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, ?, ?, ?)')->execute([$c, $P[$k]['id'], $r, $st, time()]);
};
$open = $mkclub('Offener Treff'); $hidden = $mkclub('Geheimbund', ['listed' => 0]); $queer = $mkclub('Regenbogen', ['safe_space' => 1]); $adult = $mkclub('Spätschicht', ['adult' => 1]);
foreach ([$open, $hidden, $queer] as $c) { $member($c, 'boss', 'owner'); $member($c, 'mod', 'mod'); $member($c, 'gn'); $member($c, 'vr'); $member($c, 'noperm'); }
$member($adult, 'boss', 'owner'); $member($adult, 'gn'); $member($open, 'out', 'member', 'pending');
$slug = fn(int $id): string => (string)$cdb->query('SELECT slug FROM clubs WHERE id = ' . $id)->fetchColumn();

$sync = function (): void { vo_auto_sync(); };
$chan = function (string $kind, string $ref): ?array { foreach (vo_channels_all() as $c) if ($c['kind'] === $kind && $c['ref'] === $ref) return $c; return null; };
$export = function (int $id): ?array { foreach (vo_sync_export()['channels'] as $c) if ($c['id'] === $id) return $c; return null; };
$visible = function (string $k) use ($user): array { $o = []; foreach (vo_channels_for($user($k), 'self')['channels'] as $c) $o[$c['name']] = $c; return $o; };

// ---------- Mitgliedschaft, Leitung, Konten ohne VRChat ----------
t($has('gn', 'gn_club_' . $open) && !$has('gn', 'gn_club_' . $open . '_mod'), 'Konto ohne VRChat: Mitglied bekommt die Club-Gruppe (B1)');
t($has('vr', 'gn_club_' . $open), 'Konto mit VRChat: Mitglied bekommt die Club-Gruppe');
t($has('boss', 'gn_club_' . $open . '_mod') && $has('mod', 'gn_club_' . $open . '_mod'), 'Besitz und Moderation: Leitungs-Gruppe');
t($anyClub('out') === [] && $anyClub('outv') === [], 'Bewerbung offen bzw. kein Mitglied: nichts');
t($anyClub('noperm') === [], 'Konto ohne VRChat und ohne Recht community.use: nichts');
t(!$has('gn', 'gn_club_' . $adult), '18+-Club: eine gn-Kennung ist nie Mitglied (auch wenn eine Zeile da wäre)');
t(!in_array('gn_v18', $groups('gn'), true), 'kein 18+ für gn-Konten');

// ---------- Kanäle und Namen am Server (B7) ----------
$sync();
$cOpen = $chan('club', (string)$open); $cHid = $chan('club', (string)$hidden); $cQ = $chan('club', (string)$queer); $cAd = $chan('club', (string)$adult);
t($cOpen && $cHid && $cQ && $cAd && $cHid['name'] === 'Geheimbund', 'Club-Kanäle angelegt, Klarname in der Webseiten-Liste');
t($export($cOpen['id'])['server_name'] === 'Offener Treff', 'gelisteter Club: Klarname am Server');
t($export($cHid['id'])['server_name'] === 'Club-' . $cHid['id'] && $cHid['id'] !== $hidden, 'nicht gelisteter Club: neutraler Name mit der Nummer des Kanals – die Club-Nummer könnte jedes Konto nachschlagen');
t($export($cQ['id'])['server_name'] === 'Club-' . $cQ['id'], 'Safe-Space-Club (LGBTQIA+): neutraler Name');
t($export($cAd['id'])['server_name'] === 'R-' . $cAd['id'] && $export($cAd['id'])['acl']['require'] === ['gn_v18'], '18+-Club: neutral und hinter gn_v18 wie bisher');
$tree = json_encode(array_column(vo_sync_export()['channels'], 'server_name'), JSON_UNESCAPED_UNICODE);
t(!str_contains($tree, 'Geheimbund') && !str_contains($tree, 'Regenbogen') && !str_contains($tree, 'Spätschicht'), 'kein verdeckter Name irgendwo im Kanalbaum');
t(isset($visible('gn')['Geheimbund']) && !isset($visible('out')['Geheimbund']), 'Mitglied sieht den richtigen Namen, Fremde sehen den Kanal nicht');
$cdb->prepare('UPDATE clubs SET listed = 0 WHERE id = ?')->execute([$open]);
t($export($cOpen['id'])['server_name'] === 'Club-' . $cOpen['id'], 'Club wird ungelistet: sofort neutral, auch vor dem nächsten Abgleich');
$cdb->prepare('UPDATE clubs SET listed = 1 WHERE id = ?')->execute([$open]);

// Sensibles erkennt nur gq_loggable (gcqueer.php) – für Clubs, Räume und Events dieselbe Regel
$srv = fn(int $id): string => $export($id)['server_name'];
$setc = fn(string $f, $v) => $cdb->prepare("UPDATE clubs SET $f = ? WHERE id = ?")->execute([$v, $open]);
foreach (['name' => 'Schwule Gamer', 'descr' => 'Selbsthilfe bei Depression'] as $f => $v) {
    $was = $cdb->query("SELECT $f FROM clubs WHERE id = $open")->fetchColumn(); $setc($f, $v); $sync();
    t($srv($cOpen['id']) === 'Club-' . $cOpen['id'] && $act('gn', 'voice_info', ['club' => (string)$open])['voice']['hidden_name'] === true, "sensibles Wort im Club ($f): neutral, Hinweis für die Mitglieder");
    $setc($f, $was); $sync();
}
t($srv($cOpen['id']) === 'Offener Treff' && $act('gn', 'voice_info', ['club' => (string)$open])['voice']['hidden_name'] === false, 'danach wieder Klarname');
// Umbenannt und veröffentlicht: der alte, verdeckte Name darf auch vor dem nächsten Abgleich nicht in den Baum
$setc('name', 'Verdeckter Name'); $setc('listed', 0); $sync(); $setc('name', 'Offener Treff'); $setc('listed', 1);
t(vo_channel($cOpen['id'])['name'] === 'Verdeckter Name' && $srv($cOpen['id']) === 'Club-' . $cOpen['id'], 'Name noch nicht abgeglichen: neutral statt alter Name');
$act('boss', 'update', ['club' => (string)$open, 'descr' => 'Nur Spiele']);
t($srv($cOpen['id']) === 'Offener Treff', 'Club-Einstellungen gespeichert: Sprachraum sofort abgeglichen');
vo_db()->prepare('UPDATE voice_channels SET custom = 1, name = ? WHERE id = ?')->execute(['Pride-Ecke', $cOpen['id']]);
$x1 = $srv($cOpen['id']); vo_db()->prepare('UPDATE voice_channels SET name = ? WHERE id = ?')->execute(['Halle 1', $cOpen['id']]);
t($x1 === 'Club-' . $cOpen['id'] && $srv($cOpen['id']) === 'Halle 1', 'vom Admin angepasster Name: gleiche Erkennung, sonst unverändert');
vo_db()->prepare('UPDATE voice_channels SET custom = 0 WHERE id = ?')->execute([$cOpen['id']]); $sync();
$cdb->exec('ALTER TABLE clubs RENAME COLUMN listed TO listed_weg');
$names = array_map(fn($c) => vo_channel($c)['name'] === $srv($c), [$cOpen['id'], $cHid['id']]);
$cdb->exec('ALTER TABLE clubs RENAME COLUMN listed_weg TO listed');
t($names === [false, false], 'Club-Stand nicht lesbar: alle Namen neutral'); $sync();
// gleichzeitiger Abgleich hat den Kanal doppelt angelegt: genau einer bleibt offen, und zwar immer derselbe
vo_db()->prepare("INSERT INTO voice_channels (name, kind, ref, auto, see, speak, moderate, created, updated) SELECT name, kind, ref, auto, see, speak, moderate, created, updated FROM voice_channels WHERE id = ?")->execute([$cOpen['id']]);
$dup = (int)vo_db()->lastInsertId(); $seq = [];
for ($i = 0; $i < 4; $i++) { $sync(); $seq[] = [vo_channel($cOpen['id'])['archived'], vo_channel($dup)['archived']]; }
t($seq === array_fill(0, 4, [0, 1]), 'doppelt angelegter Kanal: der ältere bleibt bei jedem Abgleich offen');
vo_db()->prepare('DELETE FROM voice_channels WHERE id = ?')->execute([$dup]);

// ---------- Unterräume ----------
$s = $slug($hidden); $so = $slug($open);
t(err(fn() => $act('gn', 'voice_room', ['club' => $so, 'name' => 'Ecke'])) !== '', 'Mitglied darf keinen Raum anlegen');
t(err(fn() => $act('out', 'voice_info', ['club' => $so])) === 'Nur für Mitglieder.', 'Fremde bekommen keinen Sprachraum-Stand');
t($act('gn', 'voice_info', ['club' => $so])['voice']['can_manage'] === false && $act('mod', 'voice_info', ['club' => $so])['voice']['can_manage'] === true, 'Mitglied liest, Leitung verwaltet');
$act('mod', 'voice_room', ['club' => $so, 'name' => 'Lounge']);
$act('boss', 'voice_room', ['club' => $so, 'name' => 'Ansage', 'speak' => 'lead']);
$act('boss', 'voice_room', ['club' => $so, 'name' => 'Dritter']);
t(str_contains(err(fn() => $act('boss', 'voice_room', ['club' => $so, 'name' => 'Vierter'])), 'Höchstens 3'), '4. Unterraum abgelehnt');
$rooms = $act('boss', 'voice_info', ['club' => $so])['voice']['rooms'];
t(err(fn() => $act('boss', 'voice_room', ['club' => $so, 'id' => $rooms[0]['id'], 'name' => str_repeat('x', 41)])) !== '', 'Name über 40 Zeichen abgelehnt');
t(err(fn() => $act('boss', 'voice_room', ['club' => $so, 'id' => $rooms[0]['id'], 'name' => 'ansage'])) === 'Diesen Raum gibt es schon.', 'doppelter Name abgelehnt');
t(err(fn() => $act('boss', 'voice_room', ['club' => $so, 'id' => $rooms[0]['id'], 'name' => ''])) !== '' && err(fn() => $act('boss', 'voice_room', ['club' => $so, 'id' => $rooms[0]['id'], 'name' => 'A', 'speak' => 'x'])) !== '', 'leerer Name und unbekanntes Sprechrecht abgelehnt');
$cdb->prepare("UPDATE clubs SET wordfilter = 'pfui' WHERE id = ?")->execute([$open]);
t(str_contains(err(fn() => $act('boss', 'voice_room', ['club' => $so, 'id' => $rooms[0]['id'], 'name' => 'P.f.u.i Raum'])), 'gefiltert'), 'Wortfilter des Clubs gilt für Raumnamen');
t(err(fn() => $act('boss', 'voice_room', ['club' => $s, 'id' => $rooms[0]['id'], 'name' => 'Klau'])) === 'Raum nicht gefunden.' && err(fn() => $act('boss', 'voice_room_del', ['club' => $s, 'id' => $rooms[0]['id']])) === 'Raum nicht gefunden.', 'Raum eines anderen Clubs lässt sich nicht ändern oder löschen');
$act('boss', 'voice_room', ['club' => $s, 'name' => 'Hinterzimmer']);
$sync();
$r1 = $chan('club', $open . ':' . $rooms[0]['id']); $r2 = $chan('club', $open . ':' . $rooms[1]['id']);
t($r1 && $r1['parent'] === $cOpen['id'] && $r1['name'] === 'Lounge' && $r2['parent'] === $cOpen['id'], 'Unterräume liegen unter dem Club-Kanal');
t($r2['speak'] === ['gn_club_' . $open . '_mod'] && $visible('gn')['Ansage']['can_speak'] === false && $visible('mod')['Ansage']['can_speak'] === true && $visible('gn')['Lounge']['can_speak'] === true, 'sprechen: alle bzw. nur Leitung');
$hr = (int)$act('boss', 'voice_info', ['club' => $s])['voice']['rooms'][0]['id'];
$cHr = $chan('club', $hidden . ':' . $hr)['id'];
t($export($cHr)['server_name'] === 'Raum-' . $cHr && $export($r1['id'])['server_name'] === 'Lounge', 'Raumname am Server nur bei sichtbarem Club');
$act('boss', 'voice_room', ['club' => $so, 'id' => $rooms[0]['id'], 'name' => 'Queere Runde']); $sync();
t($srv($r1['id']) === 'Raum-' . $r1['id'] && isset($visible('gn')['Queere Runde']) && $srv($r2['id']) === 'Ansage', 'sensibler Raumname: nur dieser Raum neutral');
$act('boss', 'voice_room', ['club' => $so, 'id' => $rooms[0]['id'], 'name' => 'Lounge']); $sync();
t(!isset(vo_group_labels()['gn_club_' . $open . ':' . $rooms[0]['id']]), 'Gruppen-Beschreibungen: Unterraum ist kein Club');
// Löschen → archiviert, neutral; neuer Raum nutzt den Kanal wieder
$act('boss', 'voice_room_del', ['club' => $so, 'id' => $rooms[2]['id']]);
$old = $chan('club', $open . ':' . $rooms[2]['id']);
$sync();
$gone = vo_channel($old['id']);
t($gone['archived'] === 1 && $gone['name'] === 'Raum-' . $old['id'] && $export($old['id'])['acl']['enter'] === ['gn_admin'], 'entfernter Raum: archiviert, neutral, nur Admins');
$act('boss', 'voice_room', ['club' => $so, 'name' => 'Neu']);
$sync();
$neu = (int)$act('boss', 'voice_info', ['club' => $so])['voice']['rooms'][2]['id'];
t($chan('club', $open . ':' . $neu)['id'] === $old['id'] && !vo_channel($old['id'])['archived'], 'neuer Raum verwendet den archivierten Kanal wieder');
// Aus / An
t(err(fn() => $act('gn', 'voice_set', ['club' => $so, 'on' => 0])) !== '', 'Mitglied darf den Sprachraum nicht ausschalten');
$act('mod', 'voice_set', ['club' => $so, 'on' => '0']);
$sync();
t(vo_channel($cOpen['id'])['archived'] === 1 && vo_channel($r1['id'])['archived'] === 1 && !isset($visible('boss')['Lounge']), 'ausgeschaltet: Club-Kanal und Räume archiviert');
$act('mod', 'voice_set', ['club' => $so, 'on' => '1']);
$sync();
t(!vo_channel($cOpen['id'])['archived'] && vo_channel($cOpen['id'])['name'] === 'Offener Treff' && vo_channel($r1['id'])['parent'] === $cOpen['id'], 'wieder an: derselbe Kanal mit richtigem Namen');
t(vo_auto_sync() === ['neu' => 0, 'geändert' => 0, 'archiviert' => 0], 'zweiter Abgleich ändert nichts');

// ---------- Austritt, Rauswurf, Bann ----------
$act('vr', 'leave', ['club' => $so]);
t(!$has('vr', 'gn_club_' . $open) && !in_array('gn_club_' . $open, array_column(vo_sync_export()['users'], 'groups', 'uid')[$P['vr']['uid']] ?? [], true), 'Austritt: Gruppe sofort weg');
$member($open, 'vr');
$act('mod', 'manage', ['club' => $so, 'do' => 'kick', 'target' => $P['gn']['id']]);
t(!$has('gn', 'gn_club_' . $open) && !isset($visible('gn')['Offener Treff']), 'Rauswurf: Kanal weg');
$member($open, 'gn');
$cdb->prepare('INSERT INTO club_bans (club_id, vrc_id, reason, until, by_id, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$open, $P['gn']['id'], 'x', 0, $P['boss']['id'], time()]);
t(!$has('gn', 'gn_club_' . $open) && $has('gn', 'gn_club_' . $hidden), 'Club-Sperre (auch bei verbliebener Mitgliedszeile): nur dieser Club weg');
$cdb->exec('DELETE FROM club_bans');
$member($open, 'gn', 'member', 'banned');
t(!$has('gn', 'gn_club_' . $open), 'ausgeschlossen: nichts');
$member($open, 'gn');
nc_db()->prepare('INSERT INTO comm_sanctions (vrc_id, banned, mute_until, note) VALUES (?, 1, 0, ?)')->execute([$P['gn']['id'], 'x']);
t($anyClub('gn') === [], 'Community-Sperre: keine Club-Kanäle');
nc_db()->exec('DELETE FROM comm_sanctions');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$P['gn']['id']]);
t($anyClub('gn') === [], 'gesperrtes Konto (gn): keine Club-Kanäle');
nx_db()->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$P['gn']['id']]);
t($has('gn', 'gn_club_' . $open), 'ohne Sperre wieder da');

// ---------- Events ----------
$ev = fn(int $club, string $title, int $start, int $dur = 3600, array $set = []) => (function () use ($cdb, $club, $title, $start, $dur, $set, $P): int {
    $cdb->prepare('INSERT INTO club_events (club_id, title, starts, ends, created_by, created, voice) VALUES (?, ?, ?, ?, ?, ?, 1)')->execute([$club, $title, $start, $start + $dur, $P['boss']['id'], time()]);
    $id = (int)$cdb->lastInsertId();
    foreach ($set as $k => $v) $cdb->prepare("UPDATE club_events SET $k = ? WHERE id = ?")->execute([$v, $id]);
    return $id;
})();
$move = fn(int $e, int $start, int $dur = 3600) => $cdb->prepare('UPDATE club_events SET starts = ?, ends = ? WHERE id = ?')->execute([$start, $start + $dur, $e]);
$rsvp = fn(int $e, string $k, string $st = 'going') => $cdb->prepare('INSERT OR REPLACE INTO club_rsvp (event_id, vrc_id, status, created) VALUES (?, ?, ?, ?)')->execute([$e, $P[$k]['id'], $st, time()]);
$e1 = $ev($open, 'Tanzabend', time() + 20 * 60);
foreach (['gn', 'out', 'outv'] as $k) $rsvp($e1, $k);
$rsvp($e1, 'vr', 'wait');
$g1 = 'gn_ev_' . $e1;
$sync();
t(!$chan('event', (string)$e1) && !$chan('event', 'root') && !$has('gn', $g1), '20 Minuten vorher: noch kein Raum');
$move($e1, time() + 10 * 60); $sync();
$ce = $chan('event', (string)$e1); $croot = $chan('event', 'root');
t($ce && $croot && $ce['parent'] === $croot['id'] && $croot['name'] === 'Events' && $croot['speak'] === ['gn_mod'], '15 Minuten vorher offen, unter dem Sammelkanal „Events“, dort spricht nur die Moderation');
t($has('gn', $g1) && $has('out', $g1) && $has('outv', $g1) && !$has('vr', $g1) && !$has('noperm', $g1), 'Zutritt: Zusage (auch ohne Mitgliedschaft), nicht Warteliste, nicht ohne Zusage');
t($has('boss', $g1) && $has('mod', $g1), 'Club-Leitung auch ohne Zusage');
t($has('vadm', $g1), 'Voice-Admins bekommen jeden offenen Event-Raum');
$x = $export($ce['id']);
t($x['server_name'] === 'Tanzabend' && $x['acl']['require'] === [$g1] && $x['acl']['enter'] === [$g1, 'gn_admin'], 'Server: Klarname, Pflicht-Gruppe für die Trennung nach dem Ende');
t(isset($visible('out')['Tanzabend'], $visible('out')['Events']) && !isset($visible('vr')['Events']), 'Kanalliste: Sammelkanal nur, wenn darunter etwas sichtbar ist');
t(!array_intersect(array_keys($visible('noperm')), ['Events', 'Tanzabend', 'Offener Treff', 'Geheimbund']), 'ohne Zugang: weder Event- noch Club-Räume');
foreach ([['members_only', 1], ['pride', 1]] as [$f, $v]) {
    $cdb->prepare("UPDATE club_events SET $f = ? WHERE id = ?")->execute([$v, $e1]);
    t($export($ce['id'])['server_name'] === 'Event-' . $ce['id'], "$f: neutraler Name am Server");
    if ($f === 'members_only') t($has('gn', $g1) && !$has('out', $g1) && !$has('outv', $g1), '„nur Mitglieder“: Zusage ohne Mitgliedschaft reicht nicht');
    $cdb->prepare("UPDATE club_events SET $f = 0 WHERE id = ?")->execute([$e1]);
}
foreach (['title' => 'CSD-Vorglühen', 'descr' => 'Treffen der Selbsthilfegruppe', 'nolog' => 1] as $f => $v) {
    $was = $cdb->query("SELECT $f FROM club_events WHERE id = $e1")->fetchColumn();
    $cdb->prepare("UPDATE club_events SET $f = ? WHERE id = ?")->execute([$v, $e1]); $sync();
    t($srv($ce['id']) === 'Event-' . $ce['id'], "sensibles Event ($f): neutral");
    $cdb->prepare("UPDATE club_events SET $f = ? WHERE id = ?")->execute([$was, $e1]);
}
$sync(); t($srv($ce['id']) === 'Tanzabend', 'danach wieder Klarname');
// Nicht gelistet bzw. „nur Mitglieder“: Zusage nur für Mitglieder, Fremde erfahren weder Titel noch Termin
$setc('listed', 0);
t($has('gn', $g1) && !$has('out', $g1) && $has('mod', $g1), 'Club nicht gelistet: alte Zusage ohne Mitgliedschaft öffnet den Raum nicht mehr');
t(err(fn() => $act('outv', 'rsvp', ['id' => $e1, 'status' => 'maybe'])) === 'Nur für Mitglieder.' && $act('gn', 'rsvp', ['id' => $e1, 'status' => 'going'])['status'] === 'going', 'Club nicht gelistet: nur Mitglieder sagen zu');
$cdb->prepare('DELETE FROM club_rsvp WHERE event_id = ? AND vrc_id = ?')->execute([$e1, $P['outv']['id']]);
t(err(fn() => $act('outv', 'rsvp', ['id' => $e1, 'status' => 'no'])) === 'Nur für Mitglieder.', 'Abmelden ohne Zusage verrät das Event nicht');
t($act('out', 'rsvp', ['id' => $e1, 'status' => 'no'])['msg'] === 'Abgemeldet.', 'eigene alte Zusage lässt sich zurücknehmen');
$setc('listed', 1); $rsvp($e1, 'out'); $rsvp($e1, 'outv');
$eM = $ev($open, 'Internes Treffen', time() + 86400, 3600, ['members_only' => 1]);
$seen = fn(?string $k): string => json_encode($k ? [$act($k, 'view', ['club' => (string)$open]), $act($k, 'calendar', [])] : [cl_calendar(null, [])], JSON_UNESCAPED_UNICODE);
t(!str_contains($seen('out'), 'Internes') && !str_contains($seen('outv'), 'Internes') && !str_contains($seen(null), 'Internes') && str_contains($seen('out'), 'Tanzabend') && str_contains($seen('gn'), 'Internes'), '„nur Mitglieder“: Club-Seite und Kalender zeigen Fremden keinen Titel');
$cdb->exec('DELETE FROM club_events WHERE id = ' . $eM);
$cdb->prepare('INSERT INTO club_bans (club_id, vrc_id, reason, until, by_id, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$open, $P['outv']['id'], 'x', 0, $P['boss']['id'], time()]);
t(!$has('outv', $g1), 'im Club gesperrt: auch kein Event-Raum');
$cdb->exec('DELETE FROM club_bans');
$rsvp($e1, 'out', 'maybe');
t(!$has('out', $g1), 'Zusage zurückgenommen: Gruppe weg');
$move($e1, time() - 3600 - 29 * 60); $sync();
t($has('gn', $g1) && !vo_channel($ce['id'])['archived'], '29 Minuten nach Ende noch offen');
$move($e1, time() - 3600 - 31 * 60); $sync();
$z = $export($ce['id']);
t(!$has('gn', $g1) && !$has('vadm', $g1) && !$has('boss', $g1) && vo_channel($ce['id'])['archived'] === 1 && vo_channel($croot['id'])['archived'] === 1, '31 Minuten nach Ende: Gruppen weg, Raum und Sammelkanal archiviert');
t($z['server_name'] === 'Event-' . $ce['id'] && $z['acl']['enter'] === ['gn_admin'] && $z['acl']['require'] === [$g1], 'vorbei: neutral, nur Admins, Pflicht-Gruppe bleibt (trennt, wer noch drin sitzt)');
// Recycling + Absage
$e2 = $ev($hidden, 'Stilles Treffen', time() + 60); $rsvp($e2, 'gn'); $sync();
$ce2 = $chan('event', (string)$e2);
t($ce2 && $ce2['id'] === $ce['id'] && $export($ce2['id'])['server_name'] === 'Event-' . $ce['id'] && $export($ce2['id'])['acl']['require'] === ['gn_ev_' . $e2], 'nächstes Event nutzt den Kanal wieder; nicht gelisteter Club → neutral');
$act('mod', 'event_cancel', ['id' => $e2]);
t(!$has('gn', 'gn_ev_' . $e2), 'Absage: Gruppe sofort weg');
$sync();
t(vo_channel($ce2['id'])['archived'] === 1, 'Absage schließt den Raum');
// 18+-Club: nur hinter gn_v18
$e3 = $ev($adult, 'Nachtprogramm', time() + 60); $rsvp($e3, 'gn'); $sync();
t(!$has('gn', 'gn_ev_' . $e3), '18+-Event: gn-Konto nie');
$x = $export($chan('event', (string)$e3)['id']);
t(str_starts_with($x['server_name'], 'R-') && $x['acl']['require'] === ['gn_v18', 'gn_ev_' . $e3] && !isset($visible('vadm')['Events']), '18+-Event: neutral, gn_v18 Pflicht, ohne Freigabe auch kein leerer Sammelkanal');
$cdb->exec("UPDATE club_events SET status = 'cancelled' WHERE club_id = " . (int)$adult);
vo_set(['auto_club' => '0']); $e4 = $ev($open, 'Aus', time() + 60);
t(!$has('boss', 'gn_ev_' . $e4), 'automatische Club-Kanäle aus: keine Event-Räume');
vo_set(['auto_club' => '1']);
$cdb->exec("UPDATE club_events SET status = 'cancelled'");

// ---------- Haken und Grenzen ----------
$start = time() + 7200;
$mkev = fn(string $k, array $in = []) => $act($k, 'event_save', $in + ['club' => $so, 'title' => 'Runde', 'starts' => $start, 'ends' => $start + 3600]);
t(err(fn() => $mkev('gn', ['voice' => 1])) !== '', 'Mitglied darf kein Event mit Sprachraum anlegen');
$ids = [];
for ($i = 0; $i < 3; $i++) $ids[] = $mkev('mod', ['voice' => 1, 'title' => 'Runde ' . $i])['id'];
$before = (int)$cdb->query('SELECT COUNT(*) FROM club_events')->fetchColumn();
t(str_contains(err(fn() => $mkev('mod', ['voice' => 1])), 'Höchstens 3') && (int)$cdb->query('SELECT COUNT(*) FROM club_events')->fetchColumn() === $before, '4. gleichzeitiger Event-Raum abgelehnt, kein Event angelegt');
$id4 = $mkev('mod')['id'];
t(str_contains(err(fn() => $act('boss', 'event_voice', ['id' => $id4, 'on' => 1])), 'Höchstens 3'), 'auch nachträglich nicht');
t(err(fn() => $act('gn', 'event_voice', ['id' => $ids[0], 'on' => 0])) !== '', 'Haken nur durch die Leitung');
$r = $act('boss', 'event_voice', ['id' => $ids[0], 'on' => '0']);
t($r['event']['voice'] === false && $act('boss', 'event_voice', ['id' => $id4, 'on' => 1])['event']['voice'] === true, 'Haken aus und an');
$mkev('mod', ['id' => $ids[1], 'title' => 'Neu betitelt']);
t((int)$cdb->query('SELECT voice FROM club_events WHERE id = ' . (int)$ids[1])->fetchColumn() === 1, 'Speichern ohne das Feld lässt den Haken stehen');
// „zur selben Zeit“: ein langes Event neben drei Räumen nacheinander sind höchstens zwei gleichzeitig
$far = time() + 20 * 86400; $long = fn(int $o, int $h) => $act('mod', 'event_save', ['club' => $so, 'title' => 'Con ' . $o, 'starts' => $far + $o * 3600, 'ends' => $far + ($o + $h) * 3600, 'voice' => 1]);
t(err(function () use ($long) { foreach ([[0, 48], [1, 2], [6, 2], [12, 2], [13, 1]] as [$o, $h]) $long($o, $h); }) === '' && str_contains(err(fn() => $long(13, 4)), 'Höchstens 3'), 'Grenze zählt wirklich gleichzeitige Räume');
t(err(fn() => $act('mod', 'event_save', ['club' => $s, 'id' => $ids[1], 'title' => 'Fremd', 'starts' => $start, 'ends' => $start + 60, 'voice' => 1])) === 'Event nicht gefunden.', 'Event eines anderen Clubs: abgelehnt');
// Gleichzeitige Aufrufe (echte Prozesse): die Obergrenzen halten
$race = function (string $code) use ($root, $tmp): array {
    $f = $tmp . '/race.php';
    file_put_contents($f, "<?php define('DATA_DIR', " . var_export(DATA_DIR, true) . "); \$_SERVER['REMOTE_ADDR'] = '127.0.0.1'; ob_start(); require '$root/inc/core/pages.php'; require_once '$root/inc/core/security.php';"
        . " require_once '$root/inc/modules/clubs.php'; cl_db(); ob_end_clean(); while (microtime(true) < (float)\$argv[1]) usleep(200);\n try { $code echo 'ok'; } catch (Throwable \$e) { echo \$e->getMessage(); }");
    $p = []; $out = []; $go = sprintf('%.3f', microtime(true) + 1.5);
    for ($i = 0; $i < 6; $i++) { $p[$i] = proc_open(db_is_mysql() ? [PHP_BINARY, $root . '/tools/ci/my.php', $f, $go, (string)$i] : [PHP_BINARY, $f, $go, (string)$i], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']], $pipes[$i]); }
    foreach ($p as $i => $h) { $out[] = trim((string)stream_get_contents($pipes[$i][1])); proc_close($h); }
    return $out;
};
$cdb->exec('DELETE FROM club_voice_rooms WHERE club_id = ' . $queer);
array_map('unlink', glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: []);   // Bremse je Minute hier nicht mitprüfen
$w = var_export($who('boss'), true); $qs = $slug($queer);
$o = $race("cl_action($w, 'voice_room', ['club' => '$qs', 'name' => 'Raum ' . \$argv[2]]);");
t((int)$cdb->query('SELECT COUNT(*) FROM club_voice_rooms WHERE club_id = ' . $queer)->fetchColumn() === 3 && count(array_keys($o, 'ok')) === 3 && count(array_filter($o, fn($x) => str_contains($x, 'Höchstens 3'))) === 3, 'sechs gleichzeitige Unterräume: genau drei angelegt (' . implode(' | ', array_unique($o)) . ')');
$o = $race("cl_action($w, 'event_save', ['club' => '$qs', 'title' => 'Rennen ' . \$argv[2], 'starts' => " . ($start) . ", 'ends' => " . ($start + 3600) . ", 'voice' => 1]);");
t((int)$cdb->query('SELECT COUNT(*) FROM club_events WHERE voice = 1 AND club_id = ' . $queer)->fetchColumn() === 3 && count(array_keys($o, 'ok')) === 3, 'sechs gleichzeitige Events mit Sprachraum: genau drei (' . implode(' | ', array_unique($o)) . ')');
$pub = cl_event_pub(cl_event_row($ids[1]), $who('gn'));
t($pub['voice'] === true && $pub['voice_manage'] === false && $pub['voice_from'] === $start - 900 && $pub['voice_until'] === $start + 5400 && $pub['voice_open'] === false
    && !array_key_exists('voice', cl_event_pub(cl_event_row($ids[1]), null)), 'Event-Ansicht: Zeiten für Angemeldete, ohne Anmeldung nichts');

// ---------- GhostCommunity (gid_action) ----------
$gid = fn(string $k, string $a, array $data, array $extra = []) => gid_action($extra + $user($k), $a, ['data' => json_encode($data)]);
t($gid('gn', 'club_voice_info', ['club' => $so])['voice']['can_manage'] === false, 'GhostCommunity: Sprachraum-Stand für Mitglieder');
$member($open, 'gn', 'mod');
t($gid('gn', 'club_voice_set', ['club' => $so, 'on' => 1])['voice']['enabled'] === true, 'GhostCommunity: gn-Leitung verwaltet');
t(str_contains(err(fn() => $gid('gn', 'club_voice_set', ['club' => $so, 'on' => 0], ['preview' => true])), 'Ansicht als Rolle') && clv_enabled($open), '„Ansicht als Rolle“ ändert nichts');
t(str_contains(err(fn() => $gid('gn', 'club_event_save', ['club' => $so, 'title' => 'Vorschau', 'starts' => $start, 'ends' => $start + 60, 'voice' => 1], ['preview' => true])), 'Ansicht als Rolle')
    && str_contains(err(fn() => $gid('gn', 'club_event_save', ['club' => $so, 'id' => $ids[1], 'title' => 'Vorschau', 'starts' => $start, 'ends' => $start + 60, 'voice' => 0], ['preview' => true])), 'Ansicht als Rolle'), '… auch nicht über den Haken beim Speichern eines Events');
$member($open, 'gn');

// ---------- Sprach-Code: Länge ----------
$many = [];
for ($i = 0; $i < 90; $i++) { $c = $mkclub('Masse ' . $i); $member($c, 'vr'); $many[] = $c; }
$big = $ev($many[0], 'Groß', time() + 60); $rsvp($big, 'vr');
$tok = vo_issue($user('vr'));
$pl = vo_token_verify($tok['password'], $AUTH, $HOST);
t(strlen(explode('.', $tok['password'])[1]) <= 3000 && in_array('gn_ev_' . $big, $pl['groups'], true), 'viele Clubs: Club-Gruppen fallen zuerst weg, die Event-Gruppe bleibt');
foreach ($many as $c) kl_club_weg($cdb, $c, array_flip(db_tables($cdb)));

// ---------- Club wird aufgelöst ----------
$sync();
$before = $chan('club', (string)$hidden);
kl_club_weg($cdb, $hidden, array_flip(db_tables($cdb)));
t(!$has('gn', 'gn_club_' . $hidden), 'aufgelöst: Gruppe sofort weg');
$sync();
t(vo_channel($before['id'])['archived'] === 1 && vo_channel($before['id'])['name'] === 'Club-' . $before['id'] && $export($before['id'])['server_name'] === 'Club-' . $before['id'], 'Kanäle archiviert, Name auch in der Webseiten-Liste entfernt');
foreach (vo_channels_all(false) as $c) if ($c['kind'] === 'club' && explode(':', $c['ref'])[0] === (string)$hidden) t(false, 'Unterraum des aufgelösten Clubs noch offen');

echo $fails ? "\n✘ $fails von $n Tests fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n";
exit($fails ? 1 : 0);
