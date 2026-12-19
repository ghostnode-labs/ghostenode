<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für den GhostID-Zugang zur Community (docs/ghostid-zugang.md, inc/modules/ghostid.php, community.php):
 * Kennung gn_<Konto> ohne VRChat, verknüpfte Konten = dieselben Daten wie die App, Zusammenführen ohne Datenverlust,
 * nie 18+ über den neuen Weg, Blockieren beidseitig, Gast/kein Recht/gesperrt/„Ansicht als Rolle“ → nein, CSRF über community.php.
 * Nur Attrappen: Wegwerf-Ordner, Test-Konten, erfundene VRChat-IDs – kein Netz außer 127.0.0.1.
 *   php tools/tests/ghostid_test.php          (SQLite)      php tools/ci/my.php tools/tests/ghostid_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gngid-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/nexusweb.php';
require_once $root . '/inc/modules/clubs.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); $nx = nx_db();
set_setting('discord_nsfw_off', '');
$tag = bin2hex(random_bytes(3));
$vid = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(str_repeat($c, 12) . $tag, 0, 12);
$one = function (PDO $d, string $sql, array $p = []) { $s = $d->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };

// ---------- Recht, Migration 19 ----------
t(isset(PERMISSIONS['community.use']) && PERMISSIONS['community.use'][1] === 'Community', 'Recht community.use existiert (Gruppe Community)');
t(SITE_SCHEMA_VERSION >= 19 && (int)$db->query('PRAGMA user_version')->fetchColumn() === SITE_SCHEMA_VERSION, 'Schema-Version >= 19 (GhostID-Zugang enthalten)');
$member = roles_default_id();
t($member > 0 && (bool)$one($db, 'SELECT 1 FROM role_permissions WHERE role_id = ? AND permission = ?', [$member, 'community.use']), 'Migration 19: Mitgliedsrolle hat community.use (' . $engine . ')');
$guest = roles_guest_row();
t($guest && !$one($db, 'SELECT 1 FROM role_permissions WHERE role_id = ? AND permission = ?', [(int)$guest['id'], 'community.use']) && !in_array('community.use', roles_guest_permissions(true), true), 'Gast-Rolle: nie community.use');
t(!in_array('community.use', ROLE_GUEST_SAFE_PERMS, true), 'community.use steht nicht auf der Gast-Erlaubt-Liste');
// Migration idempotent + Rollen mit vrcx.access
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GidNx' . $tag]); $nxRole = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$nxRole, 'vrcx.access']);
site_community_seed($db); site_community_seed($db);
t((int)$one($db, 'SELECT COUNT(*) FROM role_permissions WHERE role_id = ? AND permission = ?', [$nxRole, 'community.use']) === 1, 'Migration 19: Rollen mit vrcx.access bekommen community.use, zweimal laufen = einmal');

// ---------- Testkonten ----------
$mkRole = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $mkRole('GidUse', ['community.use']); $rNone = $mkRole('GidNone', []);
$PW = 'Test-Passwort-123!';
$U = [];
foreach (['ann', 'bob', 'cat', 'lin', 'dev', 'mia', 'nob', 'adult', 'ban', 'pre', 'evil', 'bz', 'svc', 'view', 'teen'] as $k) $U[$k] = auth_create('gid' . $k . $tag, $PW, $k === 'nob' ? $rNone : $rUse, 'Gid ' . ucfirst($k));
$user = fn(string $k) => user_load($U[$k]);
$A = fn(string $k, string $act, array $in = []) => gid_action($user($k), $act, $in);
$V = ['lin' => $vid('a'), 'dev' => $vid('b'), 'mia' => $vid('c'), 'adult' => $vid('d'), 'x' => $vid('e'), 'evil' => $vid('f'), 'bz' => $vid('9'), 'teen' => $vid('8'), 'v18' => $vid('7')];

// ---------- Kennung ----------
t(!nx_uid_ok('gn_5') && nx_cid_ok('gn_5') && nx_gn_ok('gn_5') && !nx_cid_ok('gn_0') && !nx_cid_ok('gn_05') && !nx_cid_ok('gn_') && !nx_cid_ok('gn_12345678901'), 'gn_<Konto>: nur Community-Kennung, nie eine VRChat-ID (nx_uid_ok bleibt streng)');
t(!preg_match(NW_UID, 'gn_123456') && !preg_match(NW_UID, 'gn_1234567'), 'keine Kollision mit Alt-IDs (10 Zeichen ohne Unterstrich)');
$ann = gid_who($user('ann'));
t($ann['vrc_id'] === 'gn_' . $U['ann'] && $ann['_nsfw'] === false && $ann['_mod'] === false && $ann['_linked'] === false, 'GhostID ohne VRChat: eigene Kennung gn_<Konto>, nie NSFW, keine globale Moderation');
t(nx_account('gn_' . $U['ann'])['display_name'] === 'Gid Ann', 'gn_-Konto bekommt den Anzeigenamen der GhostID');
t($A('ann', 'me', ['token' => 'x', 'vrc_id' => $V['lin'], 'key' => 'NXK1.x'])['account']['id'] === gid_pub_of((int)$U['ann']), 'kein Identitätswechsel per Parameter (token/vrc_id/key werden ignoriert)');
t(err(fn() => nx_age_grant_apply('gn_' . $U['ann'], 30, 'Test-Notiz lang genug', 'x'), '/Ungültige VRChat-User-ID/'), 'gn_-Konten bekommen nie eine 18+-Freigabe (nx_age_grant_apply lehnt ab)');

// ---------- Profil, Folgen, Gemerkt, Freunde ----------
$r = $A('ann', 'profile_save', ['profile' => json_encode(['bio' => 'Hallo aus GhostNode', 'pronouns' => 'sie/ihr', 'nsfw_bio' => 'GEHEIM', 'nsfw_facts' => ['position' => 'top'], 'links' => ['https://example.org/a']])]);
t($r['profile']['bio'] === 'Hallo aus GhostNode' && $r['profile']['pronouns'] === 'sie/ihr' && !isset($r['profile']['nsfw_bio']) && !isset($r['profile']['verified18']), 'Profil speichern (SFW) ohne VRChat');
t($one($nx, 'SELECT nsfw_bio FROM comm_profiles WHERE vrc_id = ?', ['gn_' . $U['ann']]) === '' && $one($nx, 'SELECT nsfw_facts FROM comm_profiles WHERE vrc_id = ?', ['gn_' . $U['ann']]) === '{}', 'kein 18+-Profilteil über den neuen Weg gespeichert');
$bob = gid_who($user('bob'));
$p = $A('bob', 'profile', ['id' => 'gn_' . $U['ann']])['profile'];
t($p['bio'] === 'Hallo aus GhostNode' && $p['own'] === false && $p['ghostid'] === true, 'anderes GhostID-Profil ansehen');
t(!empty($A('bob', 'follow', ['id' => 'gn_' . $U['ann'], 'on' => '1'])['following']), 'Folgen (GhostID → GhostID)');
$A('ann', 'follow', ['id' => 'gn_' . $U['bob'], 'on' => '1']);
t(array_column($A('ann', 'friends')['items'], 'id') === [gid_pub_of((int)$U['bob'])], 'Freundesliste = gegenseitiges Folgen');
t(array_column($A('bob', 'follows')['items'], 'vrc_id') === [gid_pub_of((int)$U['ann'])], 'Folge-ich-Liste');
$post = $A('ann', 'post', ['text' => 'Erster Beitrag #ghost', 'rating' => 'nsfw']);
$pid = (int)$post['post']['id'];
t($pid > 0 && $post['post']['rating'] === 'sfw', 'Beitrag schreiben – immer SFW, auch wenn „nsfw“ mitgeschickt wird');
t(in_array($pid, array_column($A('bob', 'feed', ['mode' => 'following'])['items'], 'id'), true), 'Feed „Folge ich“ zeigt den Beitrag');
$A('bob', 'save', ['id' => $pid, 'on' => '1']);
t(array_column($A('bob', 'feed', ['mode' => 'saved'])['items'], 'id') === [$pid], 'Gemerkt');

// ---------- Clubs & Events ----------
$c = $A('ann', 'club_create', ['data' => json_encode(['name' => 'Geister-Club ' . $tag, 'slug' => 'gc' . $tag, 'descr' => 'Test', 'join_mode' => 'open', 'listed' => 1, 'adult' => 1, 'rules' => str_repeat('Regel ', 5)])]);
$slug = $c['club']['slug'];
t($c['club']['adult'] === false && $c['club']['my_role'] === 'owner', 'Club anlegen als GhostID-Konto – 18+-Wunsch wird verworfen');
t(($A('bob', 'club_join', ['data' => json_encode(['club' => $slug])])['msg'] ?? '') !== '' && $A('bob', 'club_view', ['data' => json_encode(['club' => $slug])])['is_member'] === true, 'Club beitreten');
$ev = $A('ann', 'club_event_save', ['data' => json_encode(['club' => $slug, 'title' => 'Treffen', 'starts' => time() + 86400, 'ends' => time() + 90000, 'descr' => '', 'place' => 'GhostNode'])]);
$eid = (int)($ev['event']['id'] ?? ($ev['events'][0]['id'] ?? 0));
if (!$eid) $eid = (int)$one($nx, 'SELECT id FROM club_events WHERE title = ? ORDER BY id DESC', ['Treffen']);
t($eid > 0 && in_array($eid, array_column($A('bob', 'club_calendar', ['data' => json_encode(['days' => 30])])['items'], 'id'), true), 'Event anlegen + im Kalender');
t(($A('bob', 'club_rsvp', ['data' => json_encode(['id' => $eid, 'status' => 'going'])])['status'] ?? '') === 'going', 'Zusage zum Event');
t(err(fn() => $A('bob', 'club_couple_list', ['data' => '{}']), '/gibt es in GhostCommunity nicht/') && err(fn() => $A('bob', 'club_door', ['data' => '{}']), '/gibt es in GhostCommunity nicht/') && err(fn() => $A('bob', 'club_tpl_list', ['data' => '{}'])), '18+-Club-Funktionen (Paare, Einlass, Vorlagen) gesperrt');

// ---------- Blockieren beidseitig ----------
$cat = gid_who($user('cat'));
$A('cat', 'follow', ['id' => 'gn_' . $U['ann'], 'on' => '1']); $A('ann', 'follow', ['id' => 'gn_' . $U['cat'], 'on' => '1']);
$catPost = (int)$A('cat', 'post', ['text' => 'Von Cat'])['post']['id'];
$A('ann', 'block', ['id' => 'gn_' . $U['cat'], 'on' => '1']);
t(array_column($A('ann', 'blocks')['items'], 'uid') === [gid_pub_of((int)$U['cat'])], 'Blockieren (gn_-Kennung)');
t(!$one($nx, 'SELECT 1 FROM comm_follows WHERE (vrc_id = ? AND target = ?) OR (vrc_id = ? AND target = ?)', ['gn_' . $U['ann'], 'gn_' . $U['cat'], 'gn_' . $U['cat'], 'gn_' . $U['ann']]), 'Blockieren beendet Folgen in beide Richtungen');
t(err(fn() => $A('cat', 'profile', ['id' => 'gn_' . $U['ann']]), '/Nicht verfügbar/') && err(fn() => $A('ann', 'profile', ['id' => 'gn_' . $U['cat']]), '/Nicht verfügbar/'), 'Profil in beide Richtungen gesperrt');
t(err(fn() => $A('cat', 'follow', ['id' => 'gn_' . $U['ann'], 'on' => '1']), '/Nicht verfügbar/'), 'Blockierte Person kann nicht folgen');
t(!in_array($catPost, array_column($A('ann', 'feed', ['author' => '']) ['items'], 'id'), true) && !in_array($pid, array_column($A('cat', 'feed')['items'], 'id'), true), 'Beiträge in beide Richtungen ausgeblendet');
t(err(fn() => $A('cat', 'post', ['text' => 'Antwort', 'parent' => $pid]), '/Nicht verfügbar/') && err(fn() => $A('cat', 'thread', ['id' => $pid]), '/Nicht verfügbar/'), 'keine Antwort / kein Faden bei Block');
$A('ann', 'block', ['id' => 'gn_' . $U['cat'], 'on' => '0']);
t($A('cat', 'profile', ['id' => 'gn_' . $U['ann']])['profile']['bio'] === 'Hallo aus GhostNode', 'Block aufheben');

// ---------- VRChat-Aktionen ----------
foreach (['vrc_friends', 'locations', 'instances', 'world', 'groups'] as $va)
    if (!err(fn() => $A('ann', $va), '/gehört zu VRChat/')) t(false, 'VRChat-Aktion ' . $va . ' abgelehnt');
t(true, 'VRChat-Aktionen (Freunde, Orte, Instanzen, Welten, Gruppen) sauber abgelehnt');
t(err(fn() => $A('ann', 'nsfw', ['on' => '1']), '/Unbekannte Aktion/') && err(fn() => $A('ann', 'req_send', ['id' => $V['x']]), '/Unbekannte Aktion/') && err(fn() => $A('ann', 'profile_items')), 'keine 18+-Aktionen (nsfw, Anfragen, Ghost18Profil)');

t(gid_msg('Diese Person hat (noch) kein Nexus-Konto.') === 'Diese Person hat (noch) keine GhostID.' && gid_msg('Ungültige VRChat-User-ID.') === 'Ungültige Kennung.', 'Fehlertexte in GhostCommunity: GhostID statt Nexus-Konto');

// ---------- Verknüpftes Konto = dieselben Daten wie die App ----------
vrc_save_account($U['lin'], ['id' => $V['lin'], 'displayName' => 'Lin VR'], ['auth' => 'x']);
$lin = gid_who($user('lin'));
t($lin['vrc_id'] === $V['lin'] && $lin['_linked'] === true, 'VRChat auf der Webseite verbunden → Kennung = VRChat-ID');
$appWho = nc_who(['token' => nx_device_token($V['lin'], 'Test-App', $U['lin'])]);
nc_profile_save($appWho, ['bio' => 'aus der App', 'pronouns' => 'they']);
$appPost = (int)nc_create($appWho, ['text' => 'App-Beitrag', 'rating' => 'sfw'])['post']['id'];
t($A('lin', 'profile')['profile']['bio'] === 'aus der App' && in_array($appPost, array_column($A('lin', 'feed', ['author' => $V['lin']])['items'], 'id'), true), 'Webseite sieht Profil + Beitrag aus der App');
$A('lin', 'follow', ['id' => 'gn_' . $U['ann'], 'on' => '1']);
$A('lin', 'save', ['id' => $appPost, 'on' => '1']);
t(in_array('gn_' . $U['ann'], array_column(nc_follows($appWho)['items'], 'vrc_id'), true) && array_column(nc_feed($appWho, 'sfw', 0, '', ['mode' => 'saved']), 'id') === [$appPost], 'App sieht Folgen + Gemerkt von der Webseite');
// über „Mit GhostID verbinden“ verknüpfte Geräte (ohne VRChat-Sitzung auf der Webseite)
nx_account_ensure($V['dev'], 'Dev VR', 'Test');
nx_device_token($V['dev'], 'Handy', $U['dev']);
t(gid_who($user('dev'))['vrc_id'] === $V['dev'], 'App-Gerät mit GhostID verknüpft → Kennung = VRChat-ID (ohne Web-VRChat-Sitzung)');
$nx->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$V['dev']]);
t(err(fn() => gid_who($user('dev')), '/gesperrt/'), 'gesperrtes Nexus-Konto → kein Zugang über die GhostID');

// ---------- Zusammenführen ----------
$mia = gid_who($user('mia')); $gm = 'gn_' . $U['mia'];
$A('mia', 'profile_save', ['profile' => json_encode(['bio' => 'GhostID-Bio', 'pronouns' => 'sie', 'languages' => 'de, en'])]);
$A('mia', 'follow', ['id' => 'gn_' . $U['bob'], 'on' => '1']);
$A('mia', 'follow', ['id' => $V['lin'], 'on' => '1']);
$A('bob', 'follow', ['id' => $gm, 'on' => '1']);
$A('mia', 'save', ['id' => $pid, 'on' => '1']);
$miaPost = (int)$A('mia', 'post', ['text' => 'Mia vorher'])['post']['id'];
$A('mia', 'block', ['id' => 'gn_' . $U['cat'], 'on' => '1']);
$A('mia', 'club_join', ['data' => json_encode(['club' => $slug])]);
$A('mia', 'club_rsvp', ['data' => json_encode(['id' => $eid, 'status' => 'maybe'])]);
nc_mod(['vrc_id' => 'web:test', '_mod' => true, '_nsfw' => false], 'mute', ['vrc_id' => $gm, 'hours' => 5]);
// die VRChat-ID hat schon ein Profil mit Bio (gewinnt), aber ohne Pronomen (werden ergänzt), und folgt bob schon (doppelt → eins)
nx_account_ensure($V['mia'], 'Mia VR', 'Test');
$appMia = ['vrc_id' => $V['mia'], '_mod' => false, '_nsfw' => false];
nc_profile_save($appMia, ['bio' => 'VRChat-Bio']);
nc_follow($appMia, 'gn_' . $U['bob'], true);
$before = (int)$one($nx, 'SELECT COUNT(*) FROM comm_posts WHERE author = ?', [$gm]);
vrc_save_account($U['mia'], ['id' => $V['mia'], 'displayName' => 'Mia VR'], ['auth' => 'x']);
$m = gid_who($user('mia'));
t($m['vrc_id'] === $V['mia'] && !nx_account($gm), 'Verknüpfen → Kennung wechselt, gn_-Konto ist übertragen');
$pr = $A('mia', 'profile')['profile'];
t($pr['bio'] === 'VRChat-Bio' && $pr['pronouns'] === 'sie' && $pr['languages'] === 'de, en', 'Profil: VRChat-Felder gewinnen, leere werden aus dem GhostID-Profil ergänzt');
$fl = array_column($A('mia', 'follows')['items'], 'vrc_id'); sort($fl);
$exp = [gid_pub_of((int)$U['bob']), $V['lin']]; sort($exp);
t($fl === $exp && (int)$one($nx, 'SELECT COUNT(*) FROM comm_follows WHERE vrc_id = ? AND target = ?', [$V['mia'], 'gn_' . $U['bob']]) === 1, 'Folgen vereinigt, doppelte fallen zusammen');
t((bool)$one($nx, 'SELECT 1 FROM comm_follows WHERE vrc_id = ? AND target = ?', ['gn_' . $U['bob'], $V['mia']]) && !$one($nx, 'SELECT 1 FROM comm_follows WHERE target = ?', [$gm]), 'Folgende (andere → ich) werden mitgenommen');
t(array_column($A('mia', 'feed', ['mode' => 'saved'])['items'], 'id') === [$pid] && (int)$one($nx, 'SELECT COUNT(*) FROM comm_posts WHERE author = ?', [$V['mia']]) === $before, 'Gemerkt + eigene Beiträge übertragen');
t(array_column($A('mia', 'blocks')['items'], 'uid') === [gid_pub_of((int)$U['cat'])], 'Blockliste übertragen');
t($A('mia', 'club_view', ['data' => json_encode(['club' => $slug])])['is_member'] === true && $one($nx, 'SELECT status FROM club_rsvp WHERE event_id = ? AND vrc_id = ?', [$eid, $V['mia']]) === 'maybe', 'Club-Mitgliedschaft + Zusage übertragen');
t((int)nc_sanction($V['mia'])['mute_until'] > time() && !$one($nx, 'SELECT 1 FROM comm_sanctions WHERE vrc_id = ?', [$gm]), 'Stummschaltung geht mit (das Strengere gewinnt)');
$snap = json_decode((string)$one($nx, 'SELECT snapshot FROM gid_merges WHERE user_id = ? ORDER BY id DESC', [$U['mia']]), true);
t(is_array($snap) && ($snap['comm_profiles'][0]['bio'] ?? '') === 'GhostID-Bio' && count($snap['comm_follows'] ?? []) >= 3 && isset($snap['nexus_accounts']), 'Sicherung aller gn_-Zeilen in gid_merges (nichts geht verloren)');
t(gid_merge($U['mia'], $V['mia']) === 0, 'Zusammenführen ist idempotent (nichts mehr zu tun)');
$appSee = nc_who(['token' => nx_device_token($V['mia'], 'App', $U['mia'])]);
t(nc_profile($appSee, $V['mia'])['pronouns'] === 'sie' && in_array($miaPost, array_column(nc_feed($appSee, 'sfw', 0, $V['mia']), 'id'), true), 'App sieht die übertragenen Daten');
// Haken in nxweb_who (nexus.php) – gn-Daten vorhanden, danach VRChat im Web verbunden
$cat2 = 'gn_' . $U['cat'];
vrc_save_account($U['cat'], ['id' => $V['x'], 'displayName' => 'Cat VR'], ['auth' => 'x']);
nxweb_who($U['cat']);
t(!nx_account($cat2) && $one($nx, 'SELECT author FROM comm_posts WHERE id = ?', [$catPost]) === $V['x'], 'nexus.php (nxweb_who) führt ebenfalls zusammen');

// ---------- nie 18+ über den neuen Weg ----------
vrc_save_account($U['adult'], ['id' => $V['adult'], 'displayName' => 'Adult VR'], ['auth' => 'x']);
gid_who($user('adult'));
$nx->prepare("UPDATE nexus_accounts SET age_src = 'web', age_until = ?, age_status = '18+', nsfw_on = 1 WHERE vrc_id = ?")->execute([time() + 86400, $V['adult']]);
$vAdult = nx_account($V['adult']);
t(nx_nsfw_allowed($vAdult) === true, 'Vorbedingung: Konto ist Verified 18+ mit NSFW an (App-Weg)');
$ad = gid_who($user('adult'));
t($ad['_nsfw'] === false, 'neuer Weg: _nsfw bleibt aus – trotz Verified 18+ und NSFW-Schalter');
$nx->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, 'nsfw', '🔞 geheim', '[]', 0, ?, 0, 'visible', '', 0, '')")->execute([$V['adult'], time()]);
$nsfwId = (int)$nx->lastInsertId();
t(!in_array($nsfwId, array_column($A('adult', 'feed', ['rating' => 'nsfw', 'author' => $V['adult']])['items'], 'id'), true), 'kein NSFW-Beitrag im Feed (auch nicht mit rating=nsfw)');
t(err(fn() => $A('adult', 'thread', ['id' => $nsfwId]), '/NSFW/') && err(fn() => $A('adult', 'save', ['id' => $nsfwId, 'on' => '1'])), 'NSFW-Faden/Merken gesperrt');
nc_profile_save(['vrc_id' => $V['adult'], '_nsfw' => true, '_mod' => false], ['bio' => 'SFW', 'nsfw_bio' => '18+ Text', 'nsfw_facts' => ['position' => 'top']]);
$own = $A('adult', 'profile')['profile'];
$other = $A('bob', 'profile', ['id' => $V['adult']])['profile'];
t(!isset($own['nsfw_bio']) && !isset($own['nsfw_facts']) && !isset($other['nsfw_bio']) && !isset($other['verified18']) && !isset($other['link18']), 'kein 18+-Profilteil, kein Altersmerkmal – weder eigenes noch fremdes Profil');
$aClub = cl_action(nc_who(['token' => nx_device_token($V['adult'], 'App', $U['adult'])]), 'create', ['name' => '18+ Club ' . $tag, 'slug' => 'ad' . $tag, 'descr' => 'x', 'join_mode' => 'open', 'listed' => 1, 'adult' => 1, 'rules' => str_repeat('Nur Erwachsene. ', 3)]);
t($aClub['club']['adult'] === true, 'Vorbedingung: 18+-Club über die App angelegt');
t(!in_array('ad' . $tag, array_column($A('adult', 'club_list', ['data' => '{}'])['items'], 'slug'), true) && err(fn() => $A('adult', 'club_view', ['data' => json_encode(['club' => 'ad' . $tag])]), '/nicht gefunden/'), '18+-Club über den neuen Weg unsichtbar (auch für Verified 18+)');
$A('adult', 'profile_save', ['profile' => json_encode(['bio' => 'neu', 'nsfw_bio' => 'überschrieben?'])]);
t($one($nx, 'SELECT nsfw_bio FROM comm_profiles WHERE vrc_id = ?', [$V['adult']]) === '18+ Text', 'Profil speichern über den neuen Weg ändert den 18+-Teil nicht');
t(err(fn() => $A('adult', 'upload', ['data' => base64_encode('x'), 'rating' => 'nsfw'])) && (int)$one($nx, "SELECT COUNT(*) FROM comm_media WHERE owner = ? AND rating = 'nsfw'", [$V['adult']]) === 0, 'kein NSFW-Upload');

// ---------- Gast, kein Recht, gesperrt, Ansicht als Rolle ----------
t(err(fn() => gid_action(null, 'me', []), '/anmelden/'), 'Gast (kein Konto) → nein');
t(err(fn() => $A('nob', 'me'), '/Recht/'), 'Konto ohne community.use → nein');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['ban']]);
t(err(fn() => $A('ban', 'me'), '/anmelden/'), 'deaktiviertes/gebanntes Konto → nein');
$pv = role_preview_apply($user('pre'), $rNone);
t(err(fn() => gid_action($pv, 'me', []), '/Recht/') && gid_action($user('pre'), 'me', [])['account']['id'] === gid_pub_of((int)$U['pre']), '„Ansicht als Rolle“ ohne das Recht → nein (echte Rolle → ja)');
nc_mod(['vrc_id' => 'web:test', '_mod' => true, '_nsfw' => false], 'ban', ['vrc_id' => 'gn_' . $U['pre']]);
t(err(fn() => $A('pre', 'post', ['text' => 'x']), '/gesperrt/'), 'Community-Bann gilt auch für gn_-Konten');
$nx->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute(['gn_' . $U['pre']]);
t(err(fn() => $A('pre', 'me'), '/gesperrt/'), 'gesperrtes gn_-Konto → nein');

// ---------- Prüfung 2026-12-18: Befunde ----------
// (1) 18+-Club: kein gn_-Konto und keine Person ohne Verified 18+ als Mitglied/Ziel (Einladen umging bisher ad_join_check)
$adWho = nc_who(['token' => nx_device_token($V['adult'], 'App2', $U['adult'])]);
$gTeen = gid_who($user('teen'))['vrc_id'];
t(err(fn() => cl_action($adWho, 'manage', ['club' => 'ad' . $tag, 'do' => 'invite', 'target' => $gTeen]), '/Unbekanntes Konto/') && !$one($nx, 'SELECT 1 FROM club_members WHERE vrc_id = ?', [$gTeen]), '18+-Club: gn_-Konto lässt sich nicht einladen');
t(err(fn() => cl_action($adWho, 'mod_ban', ['club' => 'ad' . $tag, 'target' => $gTeen, 'reason' => 'Test']), '/Unbekanntes Konto/') && err(fn() => cl_action($adWho, 'task_add', ['club' => 'ad' . $tag, 'title' => 'x', 'assignee' => $gTeen])), '18+-Club: gn_-Konto ist kein Ziel (Sperre, Aufgabe)');
nx_account_ensure($V['teen'], 'Teen VR', 'Test');
t(err(fn() => cl_action($adWho, 'manage', ['club' => 'ad' . $tag, 'do' => 'invite', 'target' => $V['teen']]), '/Verified 18\+/') && !$one($nx, 'SELECT 1 FROM club_members WHERE vrc_id = ?', [$V['teen']]), '18+-Club: VRChat-ID ohne Verified 18+ lässt sich nicht einladen (wie beim Beitritt)');
nx_account_ensure($V['v18'], 'V18 VR', 'Test');
$nx->prepare("UPDATE nexus_accounts SET age_src = 'web', age_until = ?, age_status = '18+', nsfw_on = 1 WHERE vrc_id = ?")->execute([time() + 86400, $V['v18']]);
t((cl_action($adWho, 'manage', ['club' => 'ad' . $tag, 'do' => 'invite', 'target' => $V['v18']])['msg'] ?? '') !== '' && $one($nx, 'SELECT status FROM club_members WHERE vrc_id = ?', [$V['v18']]) === 'active', '18+-Club: Verified 18+ mit NSFW lässt sich einladen');
t((cl_action(['vrc_id' => 'gn_' . $U['ann'], '_mod' => false, '_nsfw' => false], 'manage', ['club' => $slug, 'do' => 'invite', 'target' => $gTeen])['msg'] ?? '') !== '', 'SFW-Club: gn_-Konto lässt sich weiter einladen');
// (2) Nexus-Sperre eines gn_-Kontos geht beim Verknüpfen nicht verloren (keine Bann-Umgehung)
$ge = gid_who($user('evil'))['vrc_id'];
$nx->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$ge]);
nx_account_ensure($V['evil'], 'Evil VR', 'Test');
vrc_save_account($U['evil'], ['id' => $V['evil'], 'displayName' => 'Evil VR'], ['auth' => 'x']);
t(err(fn() => gid_who($user('evil')), '/gesperrt/') && (int)nx_account($V['evil'])['banned'] === 1 && !nx_account($ge), 'gesperrtes gn_-Konto → nach dem Zusammenführen ist die VRChat-ID gesperrt');
// (3) Club-Sperre eines gn_-Kontos gewinnt gegen eine Mitgliedschaft der VRChat-ID
$gb = gid_who($user('bz'))['vrc_id'];
$A('bz', 'club_join', ['data' => json_encode(['club' => $slug])]);
$A('ann', 'club_ban', ['data' => json_encode(['club' => $slug, 'target' => $gb, 'hours' => 0, 'reason' => 'Test'])]);
nx_account_ensure($V['bz'], 'Bz VR', 'Test');
cl_action(['vrc_id' => $V['bz'], '_mod' => false, '_nsfw' => false], 'join', ['club' => $slug]);
t($one($nx, 'SELECT status FROM club_members WHERE vrc_id = ? AND club_id = (SELECT id FROM clubs WHERE slug = ?)', [$V['bz'], $slug]) === 'active', 'Vorbedingung: VRChat-ID ist aktives Club-Mitglied, gn_ gesperrt');
vrc_save_account($U['bz'], ['id' => $V['bz'], 'displayName' => 'Bz VR'], ['auth' => 'x']);
gid_who($user('bz'));
t(!$one($nx, 'SELECT 1 FROM club_members WHERE vrc_id = ? AND club_id = (SELECT id FROM clubs WHERE slug = ?)', [$V['bz'], $slug]) && (bool)$one($nx, 'SELECT 1 FROM club_bans WHERE vrc_id = ?', [$V['bz']]), 'Zusammenführen: Club-Sperre gewinnt, Mitgliedschaft der VRChat-ID endet');
$sb = json_decode((string)$one($nx, 'SELECT snapshot FROM gid_merges WHERE user_id = ? ORDER BY id DESC', [$U['bz']]), true);
t(($sb['club_members_vrc'][0]['vrc_id'] ?? '') === $V['bz'], 'beendete Mitgliedschaft steht in der Sicherung');
// (4) eigene 18+-Beiträge lassen sich über den neuen Weg weder ändern noch löschen
t(err(fn() => $A('adult', 'edit', ['id' => $nsfwId, 'text' => 'geändert']), '/nicht gefunden/') && err(fn() => $A('adult', 'delete', ['id' => $nsfwId]), '/nicht gefunden/')
    && $one($nx, 'SELECT text FROM comm_posts WHERE id = ?', [$nsfwId]) === '🔞 geheim' && $one($nx, 'SELECT status FROM comm_posts WHERE id = ?', [$nsfwId]) === 'visible', 'kein Ändern/Löschen von 18+-Beiträgen über GhostCommunity');
// (5) Bilder (GET) ohne Nebenwirkungen: kein Konto anlegen, nie 18+
$vw = gid_viewer($user('view'));
t($vw['vrc_id'] === 'gn_' . $U['view'] && $vw['_nsfw'] === false && !nx_account('gn_' . $U['view']), 'cmedia: Leser legt kein Konto an (GET ohne Nebenwirkungen)');
t(err(fn() => gid_viewer($user('nob')), '/Recht/') && err(fn() => gid_viewer(null), '/anmelden/') && err(fn() => gid_viewer($user('pre')), '/gesperrt/'), 'cmedia: ohne Recht / Gast / gesperrt → nein');
// (6) Dienst-/Bot-Konten (users.service_account) nutzen GhostCommunity nicht
if (!in_array('service_account', db_columns($db, 'users'), true)) $db->exec('ALTER TABLE users ADD COLUMN service_account INTEGER NOT NULL DEFAULT 0');
$db->prepare('UPDATE users SET service_account = 1 WHERE id = ?')->execute([$U['svc']]);
t(err(fn() => gid_who($user('svc')), '/Dienst-Konten/') && err(fn() => gid_viewer($user('svc')), '/Dienst-Konten/') && !nx_account('gn_' . $U['svc']), 'Dienst-Konto → kein Zugang, keine Kennung');

// ---------- community.php über HTTP: CSRF, Gast, Recht ----------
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
[$c0, $b0] = $http('/community.php', '', ['act' => 'me']);
t(in_array($c0, [302, 403], true) && !str_contains($b0, '"account"'), 'HTTP: Gast-POST → abgewiesen (Weiterleitung zum Login)');
$http('/__login?uid=' . $U['bob'], 'jb');
[$c1, $b1] = $http('/community.php', 'jb', ['act' => 'me'], false);
t($c1 === 403 && !str_contains($b1, 'gn_'), 'HTTP: ohne CSRF-Token → 403');
[$c2, $b2] = $http('/community.php', 'jb', ['act' => 'me', 'vrc_id' => $V['lin']]);
$j2 = json_decode($b2, true);
t($c2 === 200 && ($j2['account']['id'] ?? '') === gid_pub_of((int)$U['bob']), 'HTTP: mit Sitzung + CSRF → eigene Kennung (Parameter ignoriert)');
[$c3, $b3] = $http('/community.php', 'jb', ['act' => 'friends']);
t($c3 === 200 && is_array(json_decode($b3, true)['items'] ?? null), 'HTTP: Freundesliste');
[$c4, $b4] = $http('/community.php', 'jb', ['act' => 'locations']);
t($c4 === 400 && str_contains((string)(json_decode($b4, true)['error'] ?? ''), 'VRChat'), 'HTTP: VRChat-Aktion → 400 mit Hinweis');
$http('/__login?uid=' . $U['nob'], 'jn');
[$c5] = $http('/community.php', 'jn', ['act' => 'me']);
t($c5 === 403, 'HTTP: ohne Recht community.use → 403');
[$c6, $b6] = $http('/community.php?v=profile', 'jb');
$main = (string)strstr($b6, '<div class="hs-shell"');   // Inhalt von GhostCommunity (ohne die gemeinsame Seiten-Navigation)
t($c6 === 200 && str_contains($b6, 'data-pane="profile"') && str_contains($b6, 'assets/js/community-app.js') && $main !== '' && !preg_match('~VRChat|Nexus-Konto~', $main), 'HTTP: Seite mit Bereichen, ohne VRChat-Texte');
[$c7, $b7] = $http('/community.php?v=profile', 'jn');
t($c7 === 200 && !str_contains($b7, 'data-pane=') && str_contains($b7, 'fehlt dir noch das Recht'), 'HTTP: ohne Recht keine Bereiche, Hinweis');

if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
