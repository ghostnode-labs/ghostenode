<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für GhostCommunity Etappe 2 „Chaträume im Web“ (inc/modules/community_rooms.php, ghostid.php act=room_…, community.php,
 * assets/js/community-rooms.js) – nur Testkonten mit GhostID (Kennung gn_<Konto>), keine echten Daten, kein Netz außer 127.0.0.1.
 * Rechte (alle serverseitig über rooms.php/spaces.php): Nicht-Mitglied darf nicht lesen/schreiben, Gesperrte/Stummgeschaltete nicht,
 * Moderation nur mit Recht und Rangfolge, 🔒-Kanäle nie lesbar/beschreibbar/moderierbar, nie 18+, CSRF fehlt → abgelehnt.
 *   php tools/tests/community_e2_test.php        (SQLite)      php tools/ci/my.php tools/tests/community_e2_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gncome2-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/community_rooms.php';
require_once $root . '/inc/modules/community.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (NcError | NxError | CsError $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nc = nc_db();
set_setting('discord_nsfw_off', '');
set_setting('spaces_enabled', '1'); set_setting('spaces_min_age_days', '0'); set_setting('spaces_max_per_user', '5');
$GLOBALS['__rm_live_log'] = [];
$tag = bin2hex(random_bytes(3));

// ---------- Testkonten (alle nur GhostID, ohne VRChat) ----------
$mkRole = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $mkRole('E2Use', ['community.use']); $rNone = $mkRole('E2None', []);
$PW = 'Test-Passwort-123!';
$U = [];
foreach (['ann', 'bob', 'cat', 'dan', 'eve', 'fay', 'gus', 'nob'] as $k) {
    $U[$k] = auth_create('e2' . $k . $tag, $PW, $k === 'nob' ? $rNone : $rUse, 'E2 ' . ucfirst($k));
    $db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $U[$k]]);
}
$user = fn(string $k) => user_load($U[$k]);
$A = fn(string $k, string $act, array $in = []) => gid_action($user($k), $act, $in);
$gn = fn(string $k) => 'gn_' . $U[$k];
foreach (array_keys($U) as $k) if ($k !== 'nob') gid_who($user($k));   // legt die gn_-Konten an

// ---------- Server anlegen (cs_create über die Brücke), Kanäle, Rollen ----------
t(err(fn() => $A('ann', 'room_server_create', ['name' => 'E2 Raum', 'slug' => 'e2-' . $tag, 'join_mode' => 'apply', 'visibility' => 'public']), 'Bedingungen'), 'Raum anlegen ohne Bedingungen → abgelehnt (cs_create)');
$r = $A('ann', 'room_server_create', ['name' => 'E2 Raum', 'slug' => 'e2-' . $tag, 'descr' => 'Test', 'join_mode' => 'apply', 'visibility' => 'public', 'terms' => '1']);
$SID = (int)$r['server'];
t($SID > 0, 'Raum angelegt (GhostID ohne VRChat)');
$L = $A('ann', 'room_list');
$srv = array_values(array_filter($L['servers'], fn($s) => $s['id'] === $SID))[0] ?? null;
t($srv && $srv['owner'] && count($L['servers']) === 2 && $L['servers'][0]['id'] === 0 && $L['me'] === gid_pub_of((int)$U['ann']), 'room_list: GhostNode-Server + eigener Raum, Besitzer:in, eigene Kennung aus der Sitzung');
$enc = array_values(array_filter($srv['channels'], fn($c) => $c['enc']))[0] ?? null;
t($enc && $enc['can_write'] === false && $enc['mod'] === false && !isset($enc['last_id']) && $enc['perms'] === [] && $enc['topic'] === '', 'room_list: 🔒-Kanal nur als Name – ohne Rechte, Zähler, Thema');
t(err(fn() => $A('ann', 'room_channel_save', ['server' => $SID, 'name' => 'geheim', 'enc' => '1']), 'App'), 'Kanal anlegen mit 🔒 → im Web abgelehnt');
$cat = $A('ann', 'room_category_save', ['server' => $SID, 'name' => 'Webtext']);
$CH = (int)$A('ann', 'room_channel_save', ['server' => $SID, 'name' => 'plausch', 'topic' => 'Hallo', 'category' => $cat['id']])['id'];
$ANN = (int)$A('ann', 'room_channel_save', ['server' => $SID, 'name' => 'neuigkeiten', 'type' => 'announce'])['id'];
t($CH > 0 && $ANN > 0, 'Kategorie + Text-Kanal + Ankündigungs-Kanal angelegt (Besitzer:in)');
$ENC = (int)$enc['id'];

// ---------- Nicht-Mitglied ----------
t(err(fn() => $A('dan', 'room_feed', ['room' => $CH]), 'Mitglieder'), 'Nicht-Mitglied: Nachrichten lesen → abgelehnt');
t(err(fn() => $A('dan', 'room_send', ['room' => $CH, 'text' => 'Hallo']), 'Mitglieder'), 'Nicht-Mitglied: schreiben → abgelehnt');
t(err(fn() => $A('dan', 'room_members', ['room' => $CH])) && err(fn() => $A('dan', 'room_pins', ['room' => $CH])), 'Nicht-Mitglied: Mitglieder/Angeheftetes → abgelehnt');
t(err(fn() => $A('dan', 'room_info', ['server' => $SID]), 'Mitglieder') && err(fn() => $A('dan', 'room_audit', ['server' => $SID])), 'Nicht-Mitglied: Einstellungen/Protokoll → abgelehnt');
t(err(fn() => $A('dan', 'room_channel_save', ['server' => $SID, 'name' => 'hack'])) && err(fn() => $A('dan', 'room_category_save', ['server' => $SID, 'name' => 'hack'])), 'Nicht-Mitglied: Kanal/Kategorie anlegen → abgelehnt');
t(err(fn() => $A('dan', 'room_mod', ['room' => $CH, 'do' => 'queue'])), 'Nicht-Mitglied: Moderation → abgelehnt');
t(!array_filter($A('dan', 'room_list')['servers'], fn($s) => $s['id'] === $SID), 'Nicht-Mitglied: Raum erscheint nicht in room_list');

// ---------- Beitritt: Einladung, öffentliche Liste, nicht gelistet ----------
t(err(fn() => $A('bob', 'room_invite', ['server' => $SID]), 'Team'), 'Einladung erstellen ohne Recht → abgelehnt');
$code = $A('ann', 'room_invite', ['server' => $SID, 'uses' => 10, 'days' => 7])['code'];
t(strlen($code) === 14, 'Einladung vom Besitzer');
t($A('bob', 'room_join', ['code' => $code])['server'] === $SID, 'Beitritt mit Einladungscode');
foreach (['cat', 'eve', 'fay'] as $k) $A($k, 'room_join', ['code' => $code]);
$disc = $A('dan', 'room_discover');
t(count(array_filter($disc['items'], fn($x) => $x['id'] === $SID)) === 1, 'Entdecken: öffentlich gelisteter Raum sichtbar');
$A('dan', 'room_join', ['space' => $SID, 'application' => 'Ich möchte gerne mitmachen, bitte.']);
$st = (string)$db->query('SELECT status FROM cs_members WHERE space_id = ' . $SID . ' AND user_id = ' . $U['dan'])->fetchColumn();
t($st === 'pending', 'Beitritt über die Liste (Modus „Anfrage“) → wartet auf das Team, kein Zugriff');
t(err(fn() => $A('dan', 'room_feed', ['room' => $CH])), 'Anfrage offen: weiterhin kein Lesezugriff');
$un = (int)$A('fay', 'room_server_create', ['name' => 'Heimlich', 'slug' => 'hm-' . $tag, 'join_mode' => 'open', 'visibility' => 'unlisted', 'terms' => '1'])['server'];
t(err(fn() => $A('gus', 'room_join', ['space' => $un]), 'nicht gefunden') && !array_filter($A('gus', 'room_discover')['items'], fn($x) => $x['id'] === $un), 'nicht gelisteter Raum: weder in der Liste noch per Raum-Nummer beitretbar');
$pubOpen = (int)$A('dan', 'room_server_create', ['name' => 'Offen', 'slug' => 'of-' . $tag, 'join_mode' => 'open', 'visibility' => 'public', 'terms' => '1'])['server'];
t($A('gus', 'room_join', ['space' => $pubOpen])['server'] === $pubOpen, 'öffentlicher offener Raum: Beitritt aus der Liste');
t(err(fn() => $A('gus', 'room_leave', ['server' => 0]), 'nicht gefunden') && $A('gus', 'room_leave', ['server' => $pubOpen])['ok'], 'Verlassen: GhostNode-Server nie, eigener Beitritt ja');
t(err(fn() => $A('ann', 'room_leave', ['server' => $SID]), 'Besitzer'), 'Besitzer:in kann nicht austreten');
// Teamrolle Moderation für cat (Rangfolge: Besitzer ann > Moderation cat > Mitglied bob)
$space = cs_space_by_id($SID);
cs_set_role($U['ann'], $space, $U['cat'], 'mod');

// ---------- Lesen / Schreiben ----------
$p1 = $A('bob', 'room_send', ['room' => $CH, 'text' => 'Hallo Welt <b>fett</b>', 'rating' => 'nsfw', 'media' => '["x"]']);
t($p1['post']['rating'] === 'sfw' && $p1['post']['media'] === [] && $p1['post']['text'] === 'Hallo Welt <b>fett</b>', 'Mitglied schreibt: Einstufung bleibt sfw, Parameter rating/media wirkungslos, Text roh (Ausgabe escapt der Browser per textContent)');
$f = $A('bob', 'room_feed', ['room' => $CH]);
t(count($f['items']) === 1 && $f['access']['write'] === true && $f['room']['name'] === '#plausch', 'Mitglied liest den Kanal und darf schreiben');
t(err(fn() => $A('bob', 'room_send', ['room' => $CH, 'text' => '   ']), 'Leer'), 'leere Nachricht abgelehnt');
$fa = $A('bob', 'room_feed', ['room' => $ANN]);
t($fa['access']['write'] === false && err(fn() => $A('bob', 'room_send', ['room' => $ANN, 'text' => 'Ansage']), 'Ankündigung'), 'Ankündigungs-Kanal: Mitglied liest, schreibt nicht');
t($A('ann', 'room_send', ['room' => $ANN, 'text' => 'Ansage'])['post']['id'] > 0, 'Ankündigungs-Kanal: Besitzer:in schreibt');
// 18+-Beitrag im Kanal-Datenbestand darf nie erscheinen
$nc->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, 'nsfw', 'GEHEIM18', '[]', 0, ?, 0, 'visible', '', ?, '')")->execute([$gn('bob'), time(), $CH]);
t(!str_contains(json_encode($A('bob', 'room_feed', ['room' => $CH])), 'GEHEIM18'), 'nie 18+: ein nsfw-Beitrag im Kanal erscheint im Web nicht');
t(gid_who($user('bob'))['_nsfw'] === false && gid_who($user('bob'))['_mod'] === false, 'gid_who: _nsfw und _mod immer false');

// ---------- 🔒-Kanäle: nie ----------
$encActs = [['room_feed', ['room' => $ENC]], ['room_send', ['room' => $ENC, 'text' => 'x']], ['room_members', ['room' => $ENC]], ['room_pins', ['room' => $ENC]],
    ['room_mod', ['room' => $ENC, 'do' => 'queue']], ['room_mod', ['room' => $ENC, 'do' => 'delete', 'id' => 1]], ['room_mod', ['room' => $ENC, 'do' => 'report_done', 'report' => 1]]];
$ok = true;
foreach (['ann', 'bob', 'cat'] as $k) foreach ($encActs as [$act, $in]) if (!err(fn() => $A($k, $act, $in))) { $ok = false; echo "     nicht abgelehnt: $k $act\n"; }
t($ok, '🔒-Kanal: lesen, schreiben, Mitglieder, Angeheftetes, Moderation – für alle Rollen (auch Besitzer:in) abgelehnt');
t(err(fn() => $A('bob', 'room_feed', ['room' => $ENC]), 'nur in der App'), '🔒-Kanal: Hinweis „🔒 nur in der App“');
$nc->prepare("INSERT INTO comm_room_enc (room_id, author, device, mid, env, status, created, size) VALUES (?, ?, 'dev', 'm1', 'CIPHERTEXT', 'visible', ?, 10)")->execute([$ENC, $gn('ann'), time()]);
t(!str_contains(json_encode([$A('ann', 'room_list'), $A('ann', 'room_feed', ['room' => $CH])]), 'CIPHERTEXT'), '🔒: Chiffretext taucht in keiner Web-Antwort auf');

// ---------- Moderation: nur mit Recht und Rangfolge ----------
$mid = (int)$p1['post']['id'];
$p2 = $A('ann', 'room_send', ['room' => $CH, 'text' => 'Nachricht der Besitzerin'])['post']['id'];
t(err(fn() => $A('bob', 'room_mod', ['room' => $CH, 'do' => 'timeout', 'vrc_id' => $gn('fay'), 'minutes' => 5]), 'Recht'), 'Mitglied: Auszeit geben → abgelehnt (Recht fehlt)');
t(err(fn() => $A('bob', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $gn('fay')]), 'Recht') && err(fn() => $A('bob', 'room_mod', ['room' => $CH, 'do' => 'kick', 'vrc_id' => $gn('fay')]), 'Recht'), 'Mitglied: sperren/entfernen → abgelehnt');
t(err(fn() => $A('bob', 'room_delete', ['id' => $p2]), 'Recht') || err(fn() => $A('bob', 'room_delete', ['id' => $p2])), 'Mitglied: fremde Nachricht löschen → abgelehnt');
t(err(fn() => $A('bob', 'room_mod', ['room' => $CH, 'do' => 'pin', 'id' => $mid]), 'Recht') && err(fn() => $A('bob', 'room_mod', ['room' => $CH, 'do' => 'slow', 'secs' => 30])), 'Mitglied: anheften/Langsam-Modus → abgelehnt');
t(err(fn() => $A('bob', 'room_mod', ['room' => $CH, 'do' => 'queue'])), 'Mitglied: Warteschlange → abgelehnt');
t(err(fn() => $A('bob', 'room_mod', ['room' => $CH, 'do' => 'erase_everything']), 'Unbekannt'), 'unbekannte Moderations-Aktion → abgelehnt (Liste NW_ROOM_MOD)');
t(err(fn() => $A('bob', 'room_nope', []), 'Unbekannt') && err(fn() => $A('bob', 'room_admin', [])), 'unbekannte room_-Aktion → abgelehnt');
t(err(fn() => $A('cat', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $gn('ann')]), 'Besitzer') || err(fn() => $A('cat', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $gn('ann')])), 'Moderation: Besitzer:in sperren → abgelehnt (Rangfolge)');
t(err(fn() => $A('cat', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $gn('cat')]), 'selbst'), 'Moderation: sich selbst sperren → abgelehnt');
// Moderation darf: Warteschlange, löschen (Fremde), anheften, Auszeit, Sperre – auch gegen GhostID-Kennungen
t(is_array($A('cat', 'room_mod', ['room' => $CH, 'do' => 'queue'])['held']), 'Moderation: Warteschlange sichtbar');
t($A('cat', 'room_mod', ['room' => $CH, 'do' => 'pin', 'id' => $mid])['ok'] && count($A('bob', 'room_pins', ['room' => $CH])['items']) === 1, 'Moderation: anheften, Mitglieder sehen es');
t($A('cat', 'room_mod', ['room' => $CH, 'do' => 'slow', 'secs' => 0])['ok'], 'Moderation: Langsam-Modus setzen');
$A('cat', 'room_mod', ['room' => $CH, 'do' => 'timeout', 'vrc_id' => $gn('fay'), 'minutes' => 30]);
t(err(fn() => $A('fay', 'room_send', ['room' => $CH, 'text' => 'stumm?']), 'Auszeit') && $A('fay', 'room_feed', ['room' => $CH])['access']['write'] === false, 'Auszeit (GhostID-Ziel): schreiben abgelehnt, lesen bleibt');
$A('cat', 'room_mod', ['room' => $CH, 'do' => 'unban', 'vrc_id' => $gn('fay')]);
t($A('fay', 'room_send', ['room' => $CH, 'text' => 'wieder da'])['post']['id'] > 0, 'Auszeit aufgehoben: schreiben wieder möglich');
$A('cat', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $gn('eve'), 'note' => 'Test']);
t(err(fn() => $A('eve', 'room_feed', ['room' => $CH]), 'gesperrt') && err(fn() => $A('eve', 'room_send', ['room' => $CH, 'text' => 'x']), 'gesperrt'), 'Gesperrter (GhostID-Ziel): lesen und schreiben abgelehnt');
t(!array_filter($A('eve', 'room_list')['servers'], fn($s) => $s['id'] === $SID), 'Gesperrter: Raum nicht mehr in room_list');
t($A('cat', 'room_delete', ['id' => $mid])['ok'] && (string)$nc->query('SELECT status FROM comm_posts WHERE id = ' . $mid)->fetchColumn() === 'deleted', 'Fremde Nachricht: Moderation löscht (Status gelöscht, Text leer)');
$bobPost = $A('bob', 'room_send', ['room' => $CH, 'text' => 'meine'])['post']['id'];
t($A('bob', 'room_delete', ['id' => $bobPost])['ok'], 'Eigene Nachricht löschen');
$A('cat', 'room_mod', ['room' => $CH, 'do' => 'kick', 'vrc_id' => $gn('fay')]);
t(err(fn() => $A('fay', 'room_feed', ['room' => $CH]), 'Mitglieder'), 'Entfernt (GhostID-Ziel): kein Zugriff mehr');
$ml = $A('cat', 'room_members', ['room' => $CH]);
$ids = []; foreach ($ml['groups'] as $g) foreach ($g['members'] as $m) $ids[] = $m['vrc_id'];
t(in_array(gid_pub_of((int)$U['bob']), $ids, true) && in_array(gid_pub_of((int)$U['ann']), $ids, true) && !in_array($gn('bob'), $ids, true) && !in_array(gid_pub_of((int)$U['fay']), $ids, true), 'Mitgliederliste zeigt GhostID-Mitglieder mit öffentlicher Kennung, keine Entfernten');
t(count($A('cat', 'room_audit', ['server' => $SID])['items']) > 0 && err(fn() => $A('bob', 'room_audit', ['server' => $SID]), 'Recht'), 'Protokoll: nur mit Recht „Protokoll sehen“');

// ---------- Verwaltung: Rollen/Kanäle nur mit Recht ----------
t(err(fn() => $A('bob', 'room_channel_save', ['server' => $SID, 'name' => 'x1']), 'Recht') && err(fn() => $A('cat', 'room_channel_save', ['server' => $SID, 'name' => 'x1']), 'Recht'), 'Kanal anlegen: Mitglied und Moderation (ohne „Kanäle verwalten“) → abgelehnt');
t(err(fn() => $A('bob', 'room_role_save', ['server' => $SID, 'name' => 'Boss', 'perms' => ['admin']]), 'Recht') && err(fn() => $A('cat', 'room_role_save', ['server' => $SID, 'name' => 'Boss', 'perms' => ['admin']])), 'Rolle anlegen: Mitglied/Moderation → abgelehnt');
t(err(fn() => $A('bob', 'room_channel_delete', ['id' => $CH]), 'Recht') && err(fn() => $A('bob', 'room_category_delete', ['server' => $SID, 'id' => $cat['id']]), 'Recht'), 'Kanal/Kategorie löschen: Mitglied → abgelehnt');
t(err(fn() => $A('bob', 'room_overwrite', ['room' => $CH, 'type' => 'member', 'target' => $gn('bob'), 'allow' => ['mention_all']]), 'Recht'), 'Kanal-Ausnahme setzen: Mitglied → abgelehnt');
$role = (int)$A('ann', 'room_role_save', ['server' => $SID, 'name' => 'Helfer', 'position' => 10, 'perms' => ['view', 'send', 'links', 'manage_messages']])['id'];
t($role > 0 && $A('ann', 'room_role_assign', ['server' => $SID, 'role' => $role, 'vrc_id' => $gn('bob'), 'on' => '1'])['ok'], 'Besitzer:in: Rolle anlegen und einem GhostID-Mitglied geben');
t(err(fn() => $A('bob', 'room_role_assign', ['server' => $SID, 'role' => $role, 'vrc_id' => $gn('bob'), 'on' => '0']), 'Recht'), 'Rolle entziehen ohne „Rollen verwalten“ → abgelehnt');
$bobMod = $A('bob', 'room_feed', ['room' => $CH])['access'];
t($bobMod['mod'] === true && in_array('manage_messages', $bobMod['perms'], true), 'Rolle wirkt: Helfer darf Nachrichten verwalten (Recht kommt aus rm_perms)');
t($A('ann', 'room_overwrite', ['room' => $CH, 'type' => 'role', 'target' => (string)$role, 'deny' => ['send']])['ok'] && $A('bob', 'room_feed', ['room' => $CH])['access']['write'] === false, 'Kanal-Ausnahme: Senden für die Rolle verboten → wirkt');
t($A('ann', 'room_channel_delete', ['id' => $ANN])['ok'] && err(fn() => $A('bob', 'room_feed', ['room' => $ANN])), 'Kanal schließen (Besitzer:in) → nicht mehr lesbar');
t($A('ann', 'room_role_delete', ['server' => $SID, 'id' => $role])['ok'], 'Rolle löschen (Besitzer:in)');
$A('bob', 'room_leave', ['server' => $SID]);
t(err(fn() => $A('bob', 'room_feed', ['room' => $CH])), 'Verlassen: kein Zugriff mehr');

// ---------- GhostNode-Server (Server 0): öffentlich, keine globale Moderation ----------
$g0 = array_values(array_filter($A('dan', 'room_list')['servers'], fn($s) => $s['id'] === 0))[0];
$gch = array_values(array_filter($g0['channels'], fn($c) => $c['legacy']))[0];
t($gch && $g0['builtin'] && !$g0['owner'], 'GhostNode-Server: jede GhostID liest, ist aber nie Besitzer:in');
$gp = $A('dan', 'room_send', ['room' => $gch['id'], 'text' => 'Hallo GhostNode']);
t($gp['post']['id'] > 0, 'GhostNode-Server: Mitglied schreibt in #allgemein (gleiche Prüfung wie die App)');
t(err(fn() => $A('ann', 'room_mod', ['room' => $gch['id'], 'do' => 'delete', 'id' => $gp['post']['id']]), 'Recht'), 'GhostNode-Server: GhostID hat nie globale Moderation (_mod=false)');
t(err(fn() => $A('dan', 'room_channel_save', ['server' => 0, 'name' => 'neuer']), 'Recht'), 'GhostNode-Server: Kanal anlegen ohne Recht → abgelehnt');

// ---------- Recht community.use, Konto-Identität ----------
t(err(fn() => $A('nob', 'room_list')) && err(fn() => gid_action(null, 'room_list', [])), 'ohne Recht community.use / ohne Anmeldung: room_list → abgelehnt');
t($A('bob', 'room_list', ['vrc_id' => 'usr_00000000-0000-0000-0000-000000000000'])['me'] === gid_pub_of((int)$U['bob']), 'Parameter vrc_id ändert die Identität nie');

// ---------- Review: nie 18+ im alten Feed (#allgemein des GhostNode-Servers enthält auch 18+-Beiträge) ----------
$rid0 = (int)$nc->query("SELECT id FROM comm_roles WHERE server_id = 0 AND everyone = 0 ORDER BY id DESC LIMIT 1")->fetchColumn();
$nc->prepare('INSERT INTO comm_roles (server_id, name, color, position, perms, everyone, created) VALUES (0, ?, \'\', 50, ?, 0, ?)')->execute(['E2Mod' . $tag, rm_bits(['view', 'send', 'react', 'links', 'manage_messages', 'pin']), time()]);
$rid0 = (int)$nc->lastInsertId();
$nc->prepare('INSERT INTO comm_role_members (server_id, role_id, vrc_id) VALUES (0, ?, ?)')->execute([$rid0, $gn('gus')]);
$nc->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, 'nsfw', 'FEED18PIN', '[]', 0, ?, 0, 'visible', '', 0, '')")->execute([$gn('dan'), time()]);
$n18 = (int)$nc->lastInsertId();
$nc->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, 'nsfw', 'FEED18HELD', '[]', 0, ?, 0, 'pending', '', 0, '')")->execute([$gn('dan'), time()]);
$nc->prepare('INSERT INTO comm_pins (room_id, ref, by_id, at) VALUES (?, ?, ?, ?)')->execute([$gch['id'], (string)$n18, 'app', time()]);
t(!str_contains(json_encode($A('dan', 'room_pins', ['room' => $gch['id']])), 'FEED18PIN'), 'nie 18+: angehefteter 18+-Beitrag im alten Feed erscheint im Web nicht');
t(!str_contains(json_encode($A('gus', 'room_mod', ['room' => $gch['id'], 'do' => 'queue'])), 'FEED18HELD'), 'nie 18+: Warteschlange im Web ohne 18+-Beiträge (auch mit Moderations-Rolle)');
t(err(fn() => $A('gus', 'room_mod', ['room' => $gch['id'], 'do' => 'hide', 'id' => $n18]), 'nicht gefunden') && err(fn() => $A('gus', 'room_mod', ['room' => $gch['id'], 'do' => 'unpin', 'id' => $n18]), 'nicht gefunden')
    && err(fn() => $A('gus', 'room_delete', ['id' => $n18]), 'nicht gefunden'), 'nie 18+: 18+-Beitrag lässt sich im Web nicht moderieren');
$nc->prepare('DELETE FROM comm_role_members WHERE role_id = ?')->execute([$rid0]);

// ---------- Review: Sperre gilt für alle Kennungen derselben Person (VRChat trennen ≠ Bann-Umgehung) ----------
$A('gus', 'room_join', ['code' => $code]);
$vGus = 'usr_e2e2e2e2-0000-4000-8000-' . str_pad((string)$U['gus'], 12, '0', STR_PAD_LEFT);
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$U['gus'], $vGus, 'VRGus', '', time()]);
t(gid_who($user('gus'))['vrc_id'] === $vGus && is_array($A('gus', 'room_feed', ['room' => $CH])['items']), 'verbundenes Konto liest den Raum mit der VRChat-ID');
$A('cat', 'room_mod', ['room' => $CH, 'do' => 'ban', 'vrc_id' => $vGus]);
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$U['gus']]);
t(gid_who($user('gus'))['vrc_id'] === $gn('gus') && err(fn() => $A('gus', 'room_feed', ['room' => $CH]), 'gesperrt') && err(fn() => $A('gus', 'room_send', ['room' => $CH, 'text' => 'umgangen?'])),
    'Sperre der VRChat-ID gilt nach dem Trennen auch für gn_<Konto> (keine Bann-Umgehung)');
$A('cat', 'room_mod', ['room' => $CH, 'do' => 'unban', 'vrc_id' => $gn('gus')]);
t(count($A('gus', 'room_feed', ['room' => $CH])['items']) >= 0 && (string)$nc->query('SELECT COUNT(*) FROM comm_srv_sanctions WHERE server_id = ' . $SID . " AND vrc_id IN ('" . $gn('gus') . "', '" . $vGus . "')")->fetchColumn() === '0', 'Aufheben über eine Kennung löscht die Sperre aller Kennungen');

t(err(fn() => $A('ann', 'room_role_assign', ['server' => $SID, 'role' => (int)$A('ann', 'room_role_save', ['server' => $SID, 'name' => 'Leer', 'position' => 5, 'perms' => ['view']])['id'], 'vrc_id' => 'gn_999999999', 'on' => '1']))
    && err(fn() => $A('ann', 'room_overwrite', ['room' => $CH, 'type' => 'member', 'target' => 'gn_999999999', 'allow' => ['view']])), 'erfundene gn_-Kennung: keine Rolle, keine Kanal-Ausnahme');

// ---------- Quelltext-Prüfungen ----------
$js = (string)file_get_contents($root . '/assets/js/community-rooms.js');
t(!preg_match('~\b(innerHTML|outerHTML|eval|insertAdjacentHTML|document\.write)\b~', $js) && substr_count($js, "fetch('community.php'") === 1 && !str_contains($js, 'XMLHttpRequest'), 'community-rooms.js: nur textContent, Aufrufe nur an community.php');
t(preg_match_all("~api\('([a-z_]+)'~", $js, $m) && !array_diff(array_unique($m[1]), array_merge(NW_ROOM_ACTS, ['report'])), 'community-rooms.js: ruft nur room_…-Aktionen (und report) auf');
t(!preg_match('~<script(?![^>]*\bsrc=)[^>]*>~i', (string)file_get_contents($root . '/community.php')) && str_contains((string)file_get_contents($root . '/community.php'), 'community-rooms.js'), 'community.php: Skript eingebunden, keine Inline-Skripte');
$src = (string)file_get_contents($root . '/inc/modules/community_rooms.php');
t(!preg_match('~nsfw\'\s*\]|_nsfw\'\]\s*=\s*true|_mod\'\]\s*=\s*true~', $src), 'community_rooms.php: setzt weder _nsfw noch _mod');
$tsv = (string)file_get_contents($root . '/assets/i18n/site-community-rooms.tsv'); $cols = true;
foreach (explode("\n", trim($tsv)) as $l) if ($l !== '' && !str_starts_with($l, '//') && count(explode("\t", $l)) !== 4) $cols = false;
t($cols && str_contains((string)file_get_contents($root . '/assets/js/site-dict.js'), 'Chaträume'), 'i18n: site-community-rooms.tsv 4-spaltig und im Wörterbuch gebaut');

// ---------- HTTP: CSRF, Gast, Recht über community.php ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo "ok"; exit; }'
    . ' if ($f === "community.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
require_once __DIR__ . '/_csrf.php';
$http = function (string $path, string $jar = '', ?array $post = null, bool $csrf = true) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $hdr = ['Accept: application/json', 'Origin: http://127.0.0.1:' . $port];
    if ($jar !== '' && $csrf) $hdr = array_merge($hdr, test_csrf_hdr($tmp . '/' . $jar));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $hdr];
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $tmp . '/' . $jar; $o[CURLOPT_COOKIEFILE] = $tmp . '/' . $jar; }
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, $r];
};
[$c0, $b0] = $http('/community.php', '', ['act' => 'room_list']);
t(in_array($c0, [302, 403], true) && !str_contains($b0, '"servers"'), 'HTTP: Gast → abgewiesen');
$http('/__login?uid=' . $U['cat'], 'jc');
[$c1, $b1] = $http('/community.php', 'jc', ['act' => 'room_send', 'room' => $CH, 'text' => 'ohne Token'], false);
t($c1 === 403 && !str_contains($b1, 'post'), 'HTTP: Schreiben ohne CSRF-Token → 403');
[$c1b, $b1b] = $http('/community.php', 'jc', ['act' => 'room_mod', 'room' => $CH, 'do' => 'ban', 'vrc_id' => $gn('bob')], false);
t($c1b === 403, 'HTTP: Moderations-Aktion ohne CSRF-Token → 403 (nichts geschehen)');
t((string)$nc->query("SELECT COUNT(*) FROM comm_srv_sanctions WHERE vrc_id = '" . $gn('bob') . "'")->fetchColumn() === '0', 'ohne CSRF wurde nichts gesperrt');
[$c2, $b2] = $http('/community.php', 'jc', ['act' => 'room_send', 'room' => $CH, 'text' => 'mit Token']);
$j2 = json_decode($b2, true);
t($c2 === 200 && ($j2['post']['text'] ?? '') === 'mit Token', 'HTTP: mit Sitzung + CSRF → Nachricht gesendet');
[$c3, $b3] = $http('/community.php', 'jc', ['act' => 'room_list']);
t($c3 === 200 && count(json_decode($b3, true)['servers'] ?? []) >= 2, 'HTTP: room_list mit CSRF');
[$c4, $b4] = $http('/community.php', 'jc', ['act' => 'room_feed', 'room' => $ENC]);
t($c4 === 400 && str_contains((string)(json_decode($b4, true)['error'] ?? ''), 'nur in der App'), 'HTTP: 🔒-Kanal → 400 „🔒 nur in der App“');
$http('/__login?uid=' . $U['nob'], 'jn');
[$c5] = $http('/community.php', 'jn', ['act' => 'room_list']);
t($c5 === 403, 'HTTP: ohne Recht community.use → 403');
[$c6, $b6] = $http('/community.php?v=rooms', 'jc');
t($c6 === 200 && str_contains($b6, 'data-pane="rooms"') && str_contains($b6, 'assets/js/community-rooms.js') && str_contains($b6, 'id="a-rooms"') && !str_contains($b6, 'id="s-rooms"'), 'HTTP: Seite zeigt den Bereich Chaträume und lädt das Skript');
[$c7, $b7] = $http('/community.php?v=rooms');
t($c7 === 200 && !str_contains($b7, 'data-pane="rooms"') && str_contains($b7, 'Anmeldung mit GhostID nötig'), 'HTTP: abgemeldet kein Bereich, Hinweis zur Anmeldung');

if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
