<?php
/**
 * Tests für 9.5 Chaträume (inc/modules/rooms.php, nexuscomm.php) – nur Testkonten, keine echten Daten.
 *   php tools/tests/rooms_test.php           (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/rooms_test.php    (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Prüft: Migration, alter Feed = #allgemein (alte Apps), Server/Kategorien/Kanäle, Rollen + Rechte-Bits + Kanal-Ausnahmen + Rangfolge,
 * Ankündigungen, nie 18+, Moderation (löschen, Auszeit, Entfernen, Sperre, Anheften, Langsam-Modus), Protokoll, Einladungen, Raten,
 * Auto-Moderation (zurückhalten, Mensch entscheidet), Meldeschwelle, @Erwähnungen, 🔒 nur Chiffretext + Epoche + nachprüfbare Meldungen,
 * Live-Meldungen (nur IDs), Live-Prüfweg mit Schlüssel, Datenschutz (Export/Löschen in me.php, mit CSRF). Startet kurz einen PHP-Server.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnrooms-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/nexuscomm.php';
require_once __DIR__ . '/../../inc/modules/spaces.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/toybox.php';
require_once __DIR__ . '/../../inc/modules/automod.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (NcError | NxError $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = nc_db();
if (db_is_mysql()) foreach (['comm_posts', 'comm_rooms', 'comm_categories', 'comm_roles', 'comm_role_members', 'comm_overwrites', 'comm_srv_sanctions', 'comm_room_seen', 'comm_pins', 'comm_audit', 'comm_room_enc', 'comm_room_enc_reports', 'comm_reports', 'comm_sanctions', 'nexus_accounts', 'nexus_devices', 'accounts', 'chat_devices'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) { /* neu */ } }
set_setting('community_wordfilter', 'verbotenwort');
$GLOBALS['__rm_live_log'] = [];
$find = fn(array $list, string $k, $v) => array_values(array_filter($list, fn($x) => ($x[$k] ?? null) === $v))[0] ?? null;

// ---------- Migration ----------
$hasCol = true; try { $db->query('SELECT room_id, mentions FROM comm_posts LIMIT 1')->fetchAll(); } catch (Throwable $e) { $hasCol = false; }
t($hasCol && count(array_intersect(['comm_rooms', 'comm_categories', 'comm_roles', 'comm_role_members', 'comm_overwrites', 'comm_srv_sanctions', 'comm_pins', 'comm_audit', 'comm_room_enc', 'comm_room_enc_reports'], db_tables($db))) === 10, 'Migration 23: Spalten + 10 Tabellen (' . $engine . ')');

// Testkonten (VRChat-IDs), Webseiten-Konten, Chat-Geräte
$u = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-444444444444';
$A = $u('a'); $B = $u('b'); $C = $u('c'); $M = $u('d'); $E = $u('e');   // A Besitzer:in Club, B fremd, C Mitglied, M Club-Moderation + Community-Mod, E Club-Mitglied
foreach ([$A => 'Anna', $B => 'Ben', $C => 'Cleo', $M => 'Mod', $E => 'Emil'] as $id => $nm)
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$id, $nm, time(), time()]);
$who = fn(string $id, bool $mod = false) => ['vrc_id' => $id, '_mod' => $mod, '_nsfw' => false];
$wA = $who($A); $wB = $who($B); $wC = $who($C); $wM = $who($M, true); $mM = $who($M); $wE = $who($E);
cs_schema();
$sdb = site_db();
$sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['RoomsT' . bin2hex(random_bytes(3))]); $role = (int)$sdb->lastInsertId();
$UID = [];
foreach (['A' => $A, 'B' => $B, 'C' => $C, 'M' => $M, 'E' => $E] as $k => $v) {
    $UID[$k] = auth_create('rm' . strtolower($k) . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $role, 'Rooms ' . $k);
    $sdb->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $UID[$k]]);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$UID[$k], $v, time()]);
}
$KEYS = [];
foreach (['A' => $A, 'C' => $C, 'E' => $E] as $k => $v) {
    $kp = sodium_crypto_sign_keypair(); $KEYS[$k] = ['sk' => sodium_crypto_sign_secretkey($kp), 'pk' => sodium_crypto_sign_publickey($kp), 'dev' => bin2hex(random_bytes(8))];
    $db->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")->execute([$KEYS[$k]['dev'], $v, base64_encode($KEYS[$k]['pk']), time(), time()]);
}

// alter Feed-Beitrag VOR den Kanälen (wie ein 9.5.1-Bestand)
$db->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note) VALUES (?, 'sfw', 'Alter Feed-Beitrag', '[]', 0, ?, 0, 'visible', '')")->execute([$A, time() - 100]);
$old = (int)$db->lastInsertId();

// ---------- GhostNode-Server ----------
$L = rm_list($wB);
$gn = $L['servers'][0];
t($gn['id'] === 0 && $gn['builtin'] && count($gn['categories']) === 2 && in_array('allgemein', array_column($gn['channels'], 'slug'), true) && count($gn['channels']) === 6, 'GhostNode-Server: 2 Kategorien, 6 Kanäle');
rm_seed(); t((int)$db->query('SELECT COUNT(*) FROM comm_rooms')->fetchColumn() === 6, 'Anlegen ist idempotent');
$R = []; foreach ($gn['channels'] as $r) $R[$r['slug']] = $r['id'];
t(!$find($gn['channels'], 'slug', 'allgemein')['enc'] && $find($gn['channels'], 'slug', 'allgemein')['legacy'], '#allgemein = alter Feed, 🌐 (nicht E2E)');
$feed = nc_feed($wB, 'sfw', 0, '', ['room' => $R['allgemein']]);
t(count($feed) === 1 && $feed[0]['id'] === $old, 'alter Beitrag erscheint in #allgemein (keine Daten verloren)');
$p1 = nc_create($wB, ['text' => 'Hallo #hilfe', 'room' => $R['hilfe']])['post'];
$p0 = nc_create($wB, ['text' => 'altes App-Posting ohne Raum'])['post'];
$legacy = nc_feed($wB, 'sfw');
t(in_array($p0['id'], array_column($legacy, 'id'), true) && !in_array($p1['id'], array_column($legacy, 'id'), true), 'alte App (ohne Kanal): sieht/postet #allgemein, nichts aus anderen Kanälen');
t(err(fn() => nc_create($wA, ['text' => 'x', 'rating' => 'nsfw', 'room' => $R['hilfe']]), '18+'), 'nie 18+ in Kanälen');
t(err(fn() => nc_create($wB, ['text' => 'News', 'room' => $R['ankuendigungen']]), 'Ankündigungs') && !err(fn() => nc_create($wM, ['text' => 'Neu: 9.5', 'room' => $R['ankuendigungen']])), 'Ankündigungen: nur Moderation schreibt');
t(err(fn() => rm_channel_save($wB, 0, ['name' => 'spam']), 'Kanäle verwalten') && err(fn() => rm_channel_save($wA, 0, ['name' => 'geheim', 'enc' => 1])), 'GhostNode: Kanäle nur mit Recht, nie 🔒');
$GLOBALS['__rm_live_log'] = [];
$p2 = nc_create($wA, ['text' => 'Antwort', 'parent' => $p1['id']])['post'];
t((int)nc_post_row($p2['id'])['room_id'] === $R['hilfe'] && ($GLOBALS['__rm_live_log'][0] ?? []) === ['room' => $R['hilfe'], 'ev' => 'new', 'id' => $p2['id']], 'Antwort erbt Kanal; Live-Meldung nur Kanal/Art/ID');
nc_edit($wA, $p2['id'], 'Antwort geändert');
t(end($GLOBALS['__rm_live_log'])['ev'] === 'edit' && err(fn() => nc_edit($wB, $p2['id'], 'fremd'), 'eigene') && err(fn() => nc_delete($wB, $p2['id']), 'eigene'), 'bearbeiten/löschen nur eigene (ohne Moderation)');

// ---------- Moderation GhostNode ----------
rm_mod($wM, $R['hilfe'], 'pin', ['id' => $p1['id']]);
t(err(fn() => rm_mod($wB, $R['hilfe'], 'pin', ['id' => $p1['id']]), 'Anheften') && in_array($p1['id'], array_column(rm_pins($wB, $R['hilfe'])['items'], 'id'), true), 'Anheften nur mit Recht; Liste der Anheftungen');
rm_mod($wM, $R['hilfe'], 'slow', ['secs' => 30]);
nc_create($wC, ['text' => 'erste', 'room' => $R['hilfe']]);
t(err(fn() => nc_create($wC, ['text' => 'zweite', 'room' => $R['hilfe']]), 'Langsam-Modus') && !err(fn() => nc_create($wM, ['text' => 'Mod darf', 'room' => $R['hilfe']])), 'Langsam-Modus bremst (Moderation ausgenommen)');
t(err(fn() => rm_mod($wB, $R['hilfe'], 'slow', ['secs' => 0]), 'Nachrichten verwalten'), 'Langsam-Modus nur Moderation');
rm_mod($wM, $R['hilfe'], 'slow', ['secs' => 0]);
t(err(fn() => rm_mod($wM, $R['hilfe'], 'ban', ['vrc_id' => $M]), 'selbst') && err(fn() => rm_mod($wM, $R['hilfe'], 'kick', ['vrc_id' => $C]), 'GhostNode'), 'nicht sich selbst; im GhostNode-Server kein Entfernen');
rm_mod($wM, $R['hilfe'], 'timeout', ['vrc_id' => $C, 'minutes' => 5]);
t(err(fn() => nc_create($wC, ['text' => 'noch da?', 'room' => $R['welten']]), 'Auszeit') && is_array(nc_feed($wC, 'sfw', 0, '', ['room' => $R['welten']])), 'Auszeit gilt auf dem ganzen Server: lesen ja, schreiben nein');
rm_mod($wM, $R['hilfe'], 'unban', ['vrc_id' => $C]);
rm_mod($wM, $R['hilfe'], 'delete', ['id' => $p2['id']]);
t(nc_post_row($p2['id'])['status'] === 'deleted' && in_array('Nachricht gelöscht in #hilfe', array_column(rm_audit_list($wM, 0)['items'], 'action'), true), 'Moderation löscht, Protokoll vermerkt es');
t(err(fn() => rm_audit_list($wB, 0), 'Protokoll'), 'Protokoll nur mit Recht');

// ---------- Erwähnungen + Ungelesen ----------
$last = $find(rm_list($wB)['rooms'], 'slug', 'suche-gruppe')['last_id'];
nc_create($wA, ['text' => 'Hey @Ben, kommst du mit?', 'room' => $R['suche-gruppe']]);
$sg = $find(rm_list($wB, [$R['suche-gruppe'] => max(1, $last)])['rooms'], 'slug', 'suche-gruppe');
t($sg['unread'] >= 1 && $sg['mention'] === true, 'Ungelesen + Erwähnung @Name');
$pAll = nc_create($wA, ['text' => '@alle schaut mal', 'room' => $R['events']])['post'];
t(!str_contains((string)nc_post_row($pAll['id'])['mentions'], 'all'), '@alle ohne Recht ist keine Erwähnung');

// ---------- Raten ----------
$sent = 0; $limited = false;
for ($i = 0; $i < 15; $i++) { try { nc_create($wB, ['text' => 'Nachricht Nummer ' . $i . ' ' . bin2hex(random_bytes(2)), 'room' => $R['welten']]); $sent++; } catch (NcError $e) { $limited = str_contains($e->getMessage(), 'Zu viele'); break; } }
t($limited && $sent <= RM_RATE_MIN, 'Rate je Konto: höchstens ' . RM_RATE_MIN . ' Nachrichten pro Minute (' . $sent . ')');

// ---------- Auto-Moderation ----------
$hp = nc_create($wA, ['text' => 'das ist ein verbotenwort', 'room' => $R['events']]);
t($hp['post']['status'] === 'pending' && str_contains($hp['msg'], 'Prüfung'), 'Wortfilter: Nachricht wird zurückgehalten (nicht gelöscht)');
t(!in_array($hp['post']['id'], array_column(nc_feed($wB, 'sfw', 0, '', ['room' => $R['events']]), 'id'), true), 'zurückgehalten: andere sehen nichts');
$q = am_db()->prepare("SELECT * FROM am_queue WHERE kind = 'room_msg' AND ref = ?");
$q->execute([$hp['post']['id']]); $qe = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
t($qe && $qe['status'] === 'open' && $qe['action'] === 'hold' && (int)$qe['scope_id'] === 0, 'Eintrag in der Prüf-Warteschlange (Bereich Webseite)');
t(in_array($hp['post']['id'], array_column(rm_mod($wM, $R['events'], 'queue', [])['held'], 'id'), true), 'Kanal-Warteschlange zeigt sie');
rm_mod($wM, $R['events'], 'approve', ['id' => $hp['post']['id']]);
$q->execute([$hp['post']['id']]); $qe = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
t(nc_post_row($hp['post']['id'])['status'] === 'visible' && $qe['status'] === 'approved', 'Mensch gibt frei → sichtbar, Warteschlange erledigt');
am_apply('room_msg', $hp['post']['id'], 'hidden');
t(nc_post_row($hp['post']['id'])['status'] === 'hidden', 'Admin → Auto-Moderation wirkt auf Kanal-Nachrichten');
$rp = nc_create($wA, ['text' => 'strittig', 'room' => $R['events']])['post'];
foreach ([$wB, $wC, $wM] as $w) nc_report($w, $rp['id'], 'Spam');
t(nc_post_row($rp['id'])['status'] === 'hidden', 'Meldeschwelle → ausgeblendet bis zur Prüfung');

// ---------- Community-Server (spaces.php) ----------
$slug = 'rt-' . bin2hex(random_bytes(3));
$sdb->prepare("INSERT INTO cs_spaces (slug, name, owner_id, join_mode, visibility, status, created, updated) VALUES (?, 'Testclub', ?, 'open', 'public', 'active', ?, ?)")->execute([$slug, $UID['A'], time() - 3600, time()]);
$sid = (int)$sdb->lastInsertId();
$sdb->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, 'member', 'active', ?), (?, ?, 'mod', 'active', ?)")->execute([$sid, $UID['C'], time() - 600, $sid, $UID['M'], time() - 600]);
$LA = rm_list($wA); $srv = $find($LA['servers'], 'id', $sid);
t($srv && count($srv['channels']) === 1 && $srv['channels'][0]['enc'] === true && $srv['owner'], 'Community-Server: beim ersten Öffnen 🔒 #allgemein, Besitzer:in hat alle Rechte');
$enc = $srv['channels'][0]['id'];
t(!$find(rm_list($wB)['servers'], 'id', $sid), 'Nicht-Mitglied sieht den Server nicht');
t(err(fn() => nc_create($wC, ['text' => 'Klartext?', 'room' => $enc]), 'Verschlüsselter') && err(fn() => nc_feed($wC, 'sfw', 0, '', ['room' => $enc]), 'Verschlüsselter'), '🔒-Kanal nimmt keinen Klartext an');
$pub = rm_channel_save($wA, $sid, ['name' => 'Ankündigungen', 'type' => 'announce'])['id'];
t((bool)$find(rm_list($wC)['rooms'], 'id', $pub) && err(fn() => nc_create($wC, ['text' => 'hi', 'room' => $pub]), 'Ankündigungs'), '🌐 Ankündigungs-Kanal im Club');
// Rollen + Rangfolge
$roleHelp = rm_role_save($wA, $sid, ['name' => 'Helfer', 'color' => '#33ccff', 'position' => 100, 'perms' => ['view', 'send', 'pin']])['id'];
t(err(fn() => rm_role_save($mM, $sid, ['name' => 'Chef', 'position' => 600, 'perms' => ['view']]), 'Rollen verwalten'), 'Moderation (ohne „Rollen verwalten“) legt keine Rollen an');
$roleLead = rm_role_save($wA, $sid, ['name' => 'Leitung', 'position' => 300, 'perms' => ['view', 'send', 'manage_roles']])['id'];
rm_role_assign($wA, $sid, $roleLead, $C, true);
t(err(fn() => rm_role_save($wC, $sid, ['name' => 'Über', 'position' => 400, 'perms' => ['view']]), 'unter deiner') && !err(fn() => rm_role_save($wC, $sid, ['name' => 'Unter', 'position' => 50, 'perms' => ['view']])), 'Rollen nur unter der eigenen Position');
t(err(fn() => rm_role_save($mM, $sid, ['name' => 'Bot', 'position' => 10, 'perms' => ['manage_server']])), 'Rollen verwalten braucht das Recht / nur eigene Rechte');
rm_role_assign($wA, $sid, $roleHelp, $C, true);
t(in_array('pin', $find(rm_list($wC)['rooms'], 'id', $pub)['perms'], true), 'Rolle gibt Recht (Anheften)');
rm_overwrite_set($wA, $pub, 'role', (string)$roleHelp, ['send'], []);
t(!err(fn() => nc_create($wC, ['text' => 'Helfer-News', 'room' => $pub])), 'Ausnahme: Rolle darf in Ankündigungen schreiben');
$team = rm_channel_save($wA, $sid, ['name' => 'team', 'enc' => 1])['id'];
rm_overwrite_set($wA, $team, 'role', (string)rm_everyone($sid)['id'], [], ['view']);
rm_overwrite_set($wA, $team, 'member', $M, ['view'], []);
t(!$find(rm_list($wC)['rooms'], 'id', $team) && (bool)$find(rm_list($mM)['rooms'], 'id', $team) && (bool)$find(rm_list($wA)['rooms'], 'id', $team), 'Ausnahmen: @everyone sieht Team-Kanal nicht, Person mit Erlaubnis und Besitzer:in schon');
// 🔒 Mitglieder + Epoche
$em = rm_enc_members($wA, $enc);
t(count($em['members']) === 3 && array_column($find($em['members'], 'vrc_id', $A)['devices'], 'device') === [$KEYS['A']['dev']], '🔒 Mitgliederliste (3) mit Geräten');
$mk = function (string $k, int $room, string $text, string $epoch) use ($KEYS) {
    $mid = bin2hex(random_bytes(8)); $ts = (int)(microtime(true) * 1000);
    return ['mid' => $mid, 'ts' => $ts, 'text' => $text, 'body' => ['mid' => $mid, 'dev' => $KEYS[$k]['dev'], 'epoch' => $epoch,
        'env' => ['v' => 1, 's' => bin2hex(random_bytes(8)), 'i' => 0, 'c' => base64_encode(random_bytes(48)), 'sig' => base64_encode(random_bytes(64))]],
        'rsig' => base64_encode(sodium_crypto_sign_detached(rm_report_payload($room, $mid, $ts, $text), $KEYS[$k]['sk']))];
};
$m1 = $mk('A', $enc, 'Geheime Nachricht 123', $em['epoch']);
$r1 = rm_enc_post($wA, $enc, $m1['body']);
$row = $db->query('SELECT * FROM comm_room_enc WHERE id = ' . (int)$r1['id'])->fetch(PDO::FETCH_ASSOC);
t($r1['id'] > 0 && !str_contains(json_encode($row), 'Geheime') && (int)$row['size'] > 0 && $row['author'] === $A && $row['device'] === $KEYS['A']['dev'], '🔒 Webseite speichert nur Chiffretext + Metadaten (kein Klartext)');
t(err(fn() => rm_enc_post($wA, $enc, ['epoch' => 'alt'] + $m1['body']), 'epoch'), '🔒 veraltete Epoche (Mitglieder geändert) wird abgelehnt');
t(err(fn() => rm_enc_post($wA, $enc, array_merge($m1['body'], ['dev' => $KEYS['C']['dev']])), 'Gerät'), '🔒 nur eigene Geräte');
t(err(fn() => rm_enc_post($wA, $enc, array_merge($m1['body'], ['env' => ['v' => 1, 's' => 'x', 'i' => 0, 'c' => 'Klartext', 'sig' => '']]))), '🔒 nur gültige Umschläge');
t(err(fn() => rm_enc_history($wB, $enc), 'Mitglieder'), '🔒 Fremde lesen keinen Chiffretext');
$h = rm_enc_history($wC, $enc);
t(count($h['items']) === 1 && $h['items'][0]['env']['s'] === $m1['body']['env']['s'], '🔒 Verlauf liefert Umschläge an Mitglieder');
$sdb->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, 'member', 'active', ?)")->execute([$sid, $UID['E'], time() + 5]);
$em2 = rm_enc_members($wA, $enc);
t($em2['epoch'] !== $em['epoch'] && count($em2['members']) === 4, 'neues Mitglied → neue Epoche (Sender-Schlüssel werden erneuert)');
t(count(rm_enc_history($wE, $enc)['items']) === 0, 'Verlauf erst ab Beitritt');
t(err(fn() => rm_enc_report($wC, $enc, ['id' => $r1['id'], 'text' => 'Gefälschter Text', 'ts' => $m1['ts'], 'rsig' => $m1['rsig'], 'reason' => 'Beleidigung']), 'Signatur'), 'Meldung mit verändertem Text → Signatur ungültig (Manipulation erkannt)');
$rep = rm_enc_report($wC, $enc, ['id' => $r1['id'], 'text' => $m1['text'], 'ts' => $m1['ts'], 'rsig' => $m1['rsig'], 'reason' => 'Beleidigung']);
$qq = rm_mod($mM, $enc, 'queue', []);
t($rep['verified'] && ($qq['reports'][0]['plaintext'] ?? '') === 'Geheime Nachricht 123', 'echte Meldung: Signatur geprüft, Klartext nur in der Meldung für die Moderation');
t(err(fn() => rm_enc_report($wA, $enc, ['id' => $r1['id'], 'text' => $m1['text'], 'ts' => $m1['ts'], 'rsig' => $m1['rsig'], 'reason' => 'x']), 'Eigene'), 'eigene Nachricht nicht meldbar');
rm_mod($mM, $enc, 'pin', ['id' => $r1['id']]);
t(count(rm_pins($wC, $enc)['items']) === 1, '🔒 Anheften (nur ID, Inhalt entschlüsselt die App)');
rm_mod($mM, $enc, 'delete', ['id' => $r1['id']]);
$row = $db->query('SELECT * FROM comm_room_enc WHERE id = ' . (int)$r1['id'])->fetch(PDO::FETCH_ASSOC);
t($row['status'] === 'deleted' && $row['env'] === '' && rm_enc_history($wC, $enc)['items'][0]['deleted'] === true && count(rm_pins($wC, $enc)['items']) === 0, '🔒 Löschen = Grabstein (Chiffretext weg, ID bleibt)');
t(err(fn() => rm_mod($mM, $enc, 'ban', ['vrc_id' => $A]), 'Besitzer'), 'Moderation kann die Besitzer:in nicht sperren');
$GLOBALS['__rm_live_log'] = [];
rm_mod($mM, $enc, 'kick', ['vrc_id' => $E]);
t(!$find(rm_list($wE)['servers'], 'id', $sid) && in_array(tb_hash($E), array_column($GLOBALS['__rm_live_log'], 'revoke'), true), 'Entfernen: weg vom Server, Live wirft das Konto aus allen Kanälen');
t(rm_enc_members($wA, $enc)['epoch'] !== $em2['epoch'], 'nach dem Entfernen neue Epoche (Entfernte lesen nichts Neues)');
rm_mod($mM, $pub, 'ban', ['vrc_id' => $C]);
t(err(fn() => rm_enc_history($wC, $enc), 'gesperrt') && !$find(rm_list($wC)['servers'], 'id', $sid), 'Sperre: kein Lesen mehr, Server verschwindet');
rm_mod($mM, $pub, 'unban', ['vrc_id' => $C]);
t(in_array('gesperrt', array_column(rm_audit_list($mM, $sid)['items'], 'action'), true), 'Server-Protokoll');
set_setting('spaces_enabled', '1');
$inv = rm_invite_new($wA, $sid, 2, 3);
t(strlen($inv['code']) > 8 && $inv['uses'] === 2, 'Einladung mit Anzahl und Ablauf');
t(err(fn() => rm_invite_new($wC, $sid, 1, 1), 'Team'), 'Einladungen nur vom Team');
$j = rm_join($wB, $inv['code']);
t($j['server'] === $sid && (bool)$find(rm_list($wB)['servers'], 'id', $sid), 'Beitritt über Einladung');
$hn = $find(nc_feed($wC, 'sfw', 0, '', ['room' => $pub]), 'text', 'Helfer-News');
t($hn && err(fn() => nc_mod($wM, 'hide', ['id' => $hn['id']]), 'Community-Raum'), 'globale Community-Moderation hat in Clubs keine Rechte');
nc_feed($wB, 'sfw', 0, '', ['room' => $pub, 'quiet' => true]);
$mem = rm_members($wA, $pub);
$names = array_column($mem['groups'], 'name');
t(($names[0] ?? '') === 'Besitzer:in' && in_array('Leitung', $names, true) && ($find($find($mem['groups'], 'name', 'Leitung')['members'], 'vrc_id', $C)['online'] ?? false) === true, 'Mitglieder nach Rollen gruppiert, mit online');
t(($find($find($mem['groups'], 'name', 'Mitglieder')['members'] ?? [], 'vrc_id', $B)['online'] ?? null) === false, 'Privat-Modus („quiet“): erscheint nicht als online');
t(err(fn() => rm_members($who($u('f')), $pub), 'Mitglieder'), 'Mitgliederliste nur für Mitglieder');

// ---------- Datenschutz ----------
$ex = rm_export_vrc($C);
t(count($ex['messages']) >= 2 && isset($ex['messages'][0]['channel']), 'Export: eigene Nachrichten mit Kanal');

// ---------- HTTP: Live-Prüfweg, Endpunkte, me.php mit CSRF ----------
$SECRET = bin2hex(random_bytes(24)); $tok = [];
foreach ([$B => 'b', $C => 'c'] as $id => $k) { $tok[$k] = bin2hex(random_bytes(32)); $db->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen) VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $tok[$k]), $id, 'Test', time(), time()]); }
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $f = ltrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if (!in_array($f, ["nexuscomm.php", "me.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['GN_LIVE_SECRET' => $SECRET]));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true, bool $json = false): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; if ($csrf) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array_merge($hdr, $json ? ['Content-Type: application/json'] : [])]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json ? json_encode($post) : http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r, 'json' => json_decode($r, true)];
}
try {
    t(req('/nexuscomm.php?a=live_rooms', '', ['token' => $tok['b']], [], false, true)['code'] === 403, 'Live-Prüfweg ohne Schlüssel → 403');
    $r = req('/nexuscomm.php?a=live_rooms', '', ['token' => $tok['c']], ['X-GhostNode-Live: ' . $SECRET], false, true);
    t($r['code'] === 200 && $r['json']['box'] === tb_hash($C) && in_array($R['hilfe'], $r['json']['rooms'], true) && in_array($enc, $r['json']['rooms'], true) && !in_array($team, $r['json']['rooms'], true), 'Live-Prüfweg: Briefkasten + nur sichtbare Kanäle');
    t(req('/nexuscomm.php?a=live_rooms', '', ['token' => str_repeat('0', 64)], ['X-GhostNode-Live: ' . $SECRET], false, true)['code'] === 401, 'Live-Prüfweg: ungültiges Konto → 401');
    $r = req('/nexuscomm.php?a=rooms', '', ['token' => $tok['c']], [], false, true);
    t($r['code'] === 200 && count($r['json']['servers'] ?? []) === 2 && isset($r['json']['permissions']['view']), 'Endpunkt rooms (Server, Kanäle, Rechte-Namen)');
    t(req('/nexuscomm.php?a=enc_history', '', ['token' => $tok['b'], 'room' => $team], [], false, true)['code'] === 400, 'Endpunkt enc_history: Team-Kanal ohne Sicht-Recht abgelehnt');
    $r = req('/nexuscomm.php?a=post', '', ['token' => $tok['c'], 'text' => 'per HTTP', 'room' => $R['events']], [], false, true);
    t($r['code'] === 200 && ($r['json']['post']['id'] ?? 0) > 0, 'Endpunkt post mit Kanal');
    $jar = $tmp . '/jar_c'; req('/__testlogin/' . $UID['C'], $jar);
    $same = ['Origin: http://127.0.0.1:' . $port];
    $r = req('/me.php?tab=privacy', $jar);
    t($r['code'] === 200 && str_contains($r['body'], 'Chaträume (VRC Nexus)') && str_contains($r['body'], 'rooms_delete'), 'me.php: Chaträume im Datenschutz-Center');
    $before = rm_count_vrc($C);
    $r = req('/me.php', $jar, ['tab' => 'privacy', 'action' => 'priv', 'do' => 'rooms_delete'], $same, false);
    t($r['code'] === 403 && rm_count_vrc($C) === $before && $before > 0, 'CSRF: Löschen ohne Token → 403, nichts gelöscht');
    $r = req('/me.php', $jar, ['tab' => 'privacy', 'action' => 'priv', 'do' => 'rooms_delete'], $same);
    t(in_array($r['code'], [200, 302, 303], true) && rm_count_vrc($C) === 0, 'Datenschutz: eigene Nachrichten gelöscht (mit Token)');
    $ej = json_decode(req('/me.php?export=1', $jar)['body'], true);
    t(is_array($ej) && isset($ej['chatrooms']['messages'], $ej['chatrooms']['encrypted_messages']), 'Daten-Download enthält „chatrooms“');
} finally { proc_terminate($proc); proc_close($proc); usleep(200000); }

cs_purge(cs_space_by_id($sid));
t(!$find(rm_list($wA)['servers'], 'id', $sid) && (int)$db->query('SELECT COUNT(*) FROM comm_roles WHERE server_id = ' . $sid)->fetchColumn() === 0, 'Community-Raum gelöscht → Kanäle geschlossen, Rollen/Nachrichten weg');

echo "\n" . ($fails ? "FEHLER: $fails von $n" : "Alle $n Tests bestanden") . " ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
