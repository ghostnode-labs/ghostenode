<?php
/**
 * Tests für Voice 2.0 auf der Webseite (inc/modules/voice.php, api.php?r=voice/*, Admin → 🎙 Sprachräume) – nur Testdaten und Test-Schlüssel.
 *   php tools/tests/voice_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/voice_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port) für api.php. Kein echter Mumble-Server, kein echtes VRChat.
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvoice-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
// Test-Schlüssel (zufällig je Lauf, nie echte Werte)
$AUTH = 'test-auth-' . bin2hex(random_bytes(24));
$SYNC = 'test-sync-' . bin2hex(random_bytes(24));
$HOST = 'voice.test.invalid';
foreach (['GN_VOICE_AUTH_SECRET', 'GN_VOICE_SYNC_SECRET', 'GN_VOICE_HOST', 'GN_VOICE_KEYS_FILE'] as $k) putenv($k);
putenv('GN_VOICE_KEYS_FILE=' . $tmp . '/voice.json');
ob_start();
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/voice_tab.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
require_once __DIR__ . '/../../inc/modules/oauth.php';
require_once __DIR__ . '/../../inc/modules/clubs.php';
ob_end_flush();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function thrown(callable $f, ?int $status = null): string { try { $f(); } catch (Throwable $e) { return ($status === null || ($e instanceof WaError && $e->status === $status)) ? ($e->getMessage() ?: '!') : ''; } return ''; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();

// ---------- Schema / Registrierung ----------
vo_schema();
t(count(array_intersect(['voice_settings', 'voice_channels', 'voice_tokens', 'voice_audit', 'voice_vrcgroups'], db_tables($db))) === 5 && setting('voice_schema') === VO_SCHEMA, 'Migration 1: Tabellen voice_settings, voice_channels, voice_tokens, voice_audit, voice_vrcgroups (' . $engine . ')');
$cols = db_columns($db, 'voice_channels');
t(!array_diff(['mumble_id', 'name', 'kind', 'ref', 'auto', 'see', 'speak', 'moderate', 'adult', 'position', 'archived', 'parent'], $cols), 'voice_channels hat sehen/sprechen/moderieren/18+/auto/Position');
t(!array_diff(['jti_hash', 'user_id', 'host', 'expires', 'used'], db_columns($db, 'voice_tokens')) && !in_array('token', db_columns($db, 'voice_tokens'), true), 'voice_tokens: nur Hash, Konto, Host, Ablauf, einmalig – keine Token-Spalte');
t(isset(PERMISSIONS['voice.admin'], PERMISSIONS['voice.moderate']) && in_array('voice.admin', role_permissions(1, true), true), 'Rechte voice.admin / voice.moderate, Administratoren haben sie');
t(VO_ADMIN_TABS['voice'][2] === 'voice.admin' && isset(TASKS['voice']) && TASKS['voice'][4] === true, 'Admin-Reiter (Recht voice.admin) und Aufgabe „voice“ registriert');
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adm, "array_fill_keys(VO_ADMIN_ACTIONS, 'voice.admin')") && str_contains($adm, 'admin_voice_post') && str_contains($adm, 'guard_post($perm_for[$act] ?? null)'), 'Admin-Aktionen laufen über guard_post (Herkunft + Recht voice.admin)');
t(VO_GUESTS === false && vo_panic_default() === 'mute', 'Gäste fest aus, Panik-Standard „mute“');
vo_set(['panic_default' => 'irgendwas']); t(vo_panic_default() === 'mute', 'ungültiger Panik-Wert gilt als „mute“');
vo_set(['panic_default' => 'disconnect']); t(vo_panic_default() === 'disconnect', 'Panik-Standard „disconnect“ einstellbar');
vo_set(['panic_default' => 'mute']);

// ---------- Geheimnisse ----------
t(vo_secret('auth') === '' && vo_secret('sync') === '', 'ohne Umgebung/Schlüsseldatei: keine Schlüssel');
file_put_contents($tmp . '/voice.json', json_encode(['auth_secret' => 'zu-kurz', 'sync_secret' => $SYNC]));
t(vo_secret('auth') === '' && vo_secret('sync') === $SYNC && vo_secret_source('sync') === 'file', 'Schlüsseldatei: zu kurzer Schlüssel gilt als fehlend, sync aus Datei');
putenv('GN_VOICE_AUTH_SECRET=' . $AUTH); putenv('GN_VOICE_SYNC_SECRET=' . $SYNC);
t(vo_secret('auth') === $AUTH && vo_secret_source('auth') === 'env', 'Server-Secret aus der Umgebung hat Vorrang');
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/voice.php') . (string)file_get_contents(__DIR__ . '/../../inc/admin/voice_tab.php');
t(!preg_match('/(auth|sync)_secret[\'"]?\s*=>\s*[\'"][^\'"]{8,}/', $src) && !str_contains($src, 'set_setting(\'voice_secret'), 'keine Schlüssel im Code, keine Schlüssel in den Einstellungen');

// ---------- Testkonten ----------
$mkrole = function (string $name, array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rMember = $mkrole('VoMember', ['vrcx.access']);
$rStaff = $mkrole('VoStaff', ['vrcx.access']);
$rMod = $mkrole('VoMod', ['voice.moderate']);
$rVAdm = $mkrole('VoAdmin', ['voice.admin', 'admin.access']);
nx_db();
$vrc = function (int $uid, bool $v18, bool $nsfw, bool $banned = false): string {
    $vid = 'usr_' . bin2hex(random_bytes(4)) . '-1111-2222-3333-444444444444';
    vrc_save_account($uid, ['id' => $vid, 'displayName' => 'VRC ' . $uid], ['auth' => 'test']);
    nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$vid, 'VRC ' . $uid, time(), time(), $v18 ? '18+' : '', time(), $v18 ? time() + 86400 : 0, $nsfw ? 1 : 0, $banned ? 1 : 0]);
        nx_db()->exec("UPDATE nexus_accounts SET age_src = 'web' WHERE age_until > 0");   // 9.4: nur über das Profil bestätigte Freigaben zählen
    return $vid;
};
$sfx = bin2hex(random_bytes(3));
$U = [];
foreach (['plain' => $rMember, 'clubber' => $rMember, 'adult' => $rMember, 'agenonsfw' => $rMember, 'staff' => $rStaff, 'mod' => $rMod, 'vadmin' => $rVAdm, 'banned' => $rMember, 'owner' => 1] as $k => $role)
    $U[$k] = auth_create('vo' . $k . $sfx, 'Test-Passwort-123!', $role, 'Vo ' . ucfirst($k) . ($k === 'plain' ? " <b>\x01" : ''));
$V = ['clubber' => $vrc($U['clubber'], false, false), 'adult' => $vrc($U['adult'], true, true), 'agenonsfw' => $vrc($U['agenonsfw'], true, false), 'banned' => $vrc($U['banned'], true, true, true),
      'vadmin' => $vrc($U['vadmin'], false, false), 'owner' => $vrc($U['owner'], true, true)];
$user = fn(string $k) => (function () use ($k, $U) { $st = site_db()->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$U[$k]]); return $st->fetch(PDO::FETCH_ASSOC); })();
// Clubs (Testdaten im Nexus-Modul)
$cdb = cl_db();
if (db_is_mysql()) foreach (['clubs', 'club_members'] as $tb) $cdb->exec('DELETE FROM ' . $tb);
$mkclub = function (string $name, int $adult, string $status = 'active') use ($cdb, $sfx) {
    $cdb->prepare("INSERT INTO clubs (slug, name, owner, created, status, adult) VALUES (?, ?, 'usr_x', ?, ?, ?)")->execute([strtolower($name) . '-' . $sfx, $name, time(), $status, $adult]);
    return (int)$cdb->lastInsertId();
};
$cA = $mkclub('Neon Club', 0); $cX = $mkclub('Velvet Lounge', 1); $cGone = $mkclub('Old Club', 0, 'deleted');
$member = fn(int $cid, string $vid, string $role = 'member', string $st = 'active') => $cdb->prepare('INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, ?, ?, ?)')->execute([$cid, $vid, $role, $st, time()]);
$member($cA, $V['clubber']); $member($cA, $V['adult'], 'mod'); $member($cX, $V['adult']); $member($cX, $V['clubber'], 'member', 'pending'); $member($cA, $V['banned']);

// ---------- Gruppen je Konto ----------
$g = fn(string $k) => vo_user_ctx($user($k));
t($g('plain')['groups'] === ['gn_user', 'gn_role_' . $rMember] && !$g('plain')['v18'] && !$g('plain')['admin'], 'normales Konto ohne VRChat: gn_user + eigene Rolle, kein 18+');
t($g('plain')['name'] === 'Vo Plain b' || $g('plain')['name'] === 'Vo Plain' || !preg_match('/[<>\x00-\x1F]/', $g('plain')['name']), 'Anzeigename ohne Steuerzeichen/HTML: ' . json_encode($g('plain')['name']));
t(preg_match('/^[A-Za-z0-9_.\-]+-\d+$/', $g('plain')['login']) === 1, 'Anmeldename für Mumble: nur unkritische Zeichen + ID');
$gc = $g('clubber')['groups'];
t(in_array('gn_club_' . $cA, $gc, true) && !in_array('gn_club_' . $cX, $gc, true) && !in_array('gn_club_' . $cA . '_mod', $gc, true) && !in_array('gn_v18', $gc, true), 'Club-Mitglied: nur aktiver Club, offene Bewerbung zählt nicht, kein 18+');
$ga = $g('adult');
t(in_array('gn_club_' . $cA . '_mod', $ga['groups'], true) && in_array('gn_club_' . $cX, $ga['groups'], true) && in_array('gn_v18', $ga['groups'], true) && $ga['v18'], 'Verified 18+ mit NSFW: gn_v18, Club-Moderation als _mod');
t(!in_array('gn_v18', $g('agenonsfw')['groups'], true) && !$g('agenonsfw')['v18'], 'Verified 18+ OHNE NSFW-Freigabe: kein gn_v18');
nx_db()->prepare('UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?')->execute([time() - 5, $V['adult']]);
t(!in_array('gn_v18', $g('adult')['groups'], true), 'abgelaufenes Verified 18+: kein gn_v18 (auch mit NSFW an)');
nx_db()->prepare('UPDATE nexus_accounts SET age_until = ? WHERE vrc_id = ?')->execute([time() + 86400, $V['adult']]);
$gb = $g('banned')['groups'];
t(!in_array('gn_v18', $gb, true) && !preg_grep('/^gn_club_/', $gb), 'gesperrtes Nexus-Konto: weder 18+ noch Clubs');
t(in_array('gn_mod', $g('mod')['groups'], true) && !in_array('gn_admin', $g('mod')['groups'], true), 'voice.moderate → gn_mod');
t(in_array('gn_admin', $g('vadmin')['groups'], true) && in_array('gn_mod', $g('vadmin')['groups'], true) && $g('vadmin')['admin'] && in_array('gn_admin', $g('owner')['groups'], true), 'voice.admin (und Administratoren) → gn_admin + gn_mod');

// ---------- automatische Kanäle ----------
vo_set(['auto_club' => '1', 'auto_role' => '1', 'auto_vrcgroup' => '1', 'vrcgroup_min' => '2']);
$GLOBALS['__vo_vrc_groups'] = function (int $uid) use ($U) {
    $G1 = ['groupId' => 'grp_11111111-2222-3333-4444-555555555555', 'name' => 'Ghost Crew'];
    $G2 = ['groupId' => 'grp_aaaaaaaa-2222-3333-4444-555555555555', 'name' => 'Solo Group'];
    if ($uid === $U['clubber']) return [$G1, $G2, ['groupId' => 'kaputt', 'name' => 'x']];
    if ($uid === $U['adult']) return [$G1];
    throw new RuntimeException('VRChat nicht erreichbar (Mock)');
};
t(vo_vrcgroups_refresh($U['clubber']) === 2 && vo_vrcgroups_refresh($U['adult']) === 1, 'VRChat-Gruppen zwischengespeichert (ungültige IDs verworfen)');
t(in_array('gn_vrcg_11111111222233334444555555555555', $g('clubber')['groups'], true), 'VRChat-Gruppe als gn_vrcg_<id> in den Gruppen');
$r = vo_auto_sync();
$all = vo_channels_all();
$byRef = []; foreach ($all as $c) $byRef[$c['kind'] . '|' . $c['ref']] = $c;
t(isset($byRef['public|lobby']) && $byRef['public|lobby']['name'] === 'GhostNode' && $byRef['public|lobby']['see'] === ['gn_user'], 'allgemeiner Kanal „GhostNode“ (alle Konten) angelegt');
t(isset($byRef['club|' . $cA], $byRef['club|' . $cX]) && !isset($byRef['club|' . $cGone]), 'je aktivem Club ein Kanal (gelöschter Club nicht)');
t($byRef['club|' . $cX]['adult'] === 1 && $byRef['club|' . $cA]['adult'] === 0, '18+-Club → 18+-Kanal');
t($byRef['club|' . $cA]['see'] === ['gn_club_' . $cA] && in_array('gn_club_' . $cA . '_mod', $byRef['club|' . $cA]['moderate'], true), 'Club-Kanal: sehen nur Mitglieder, moderieren Club-Leitung');
t(isset($byRef['role|' . $rMember], $byRef['role|' . $rStaff]) && !isset($byRef['role|1']), 'je Webseiten-Rolle ein Kanal (ohne Administrator-Systemrolle)');
t(isset($byRef['vrcgroup|grp_11111111-2222-3333-4444-555555555555']) && !isset($byRef['vrcgroup|grp_aaaaaaaa-2222-3333-4444-555555555555']), 'VRChat-Gruppe ab 2 GhostIDs ein Kanal (Einzel-Gruppe nicht)');
t(vo_auto_sync() === ['neu' => 0, 'geändert' => 0, 'archiviert' => 0], 'zweiter Abgleich ändert nichts');
$cdb->prepare("UPDATE clubs SET status = 'deleted' WHERE id = ?")->execute([$cA]);
vo_auto_sync();
t(vo_channel($byRef['club|' . $cA]['id'])['archived'] === 1, 'gelöschter Club → Kanal archiviert, nicht gelöscht');
$cdb->prepare("UPDATE clubs SET status = 'active' WHERE id = ?")->execute([$cA]);
vo_auto_sync();
t(vo_channel($byRef['club|' . $cA]['id'])['archived'] === 0, 'Club wieder da → Kanal wieder aktiv');
vo_set(['auto_role' => '0']); vo_auto_sync();
t(vo_channel($byRef['role|' . $rMember]['id'])['archived'] === 1, 'Schalter „je Rolle“ aus → Rollen-Kanäle archiviert (eigener Schalter)');
vo_set(['auto_role' => '1']); vo_auto_sync();
// Admin passt einen automatischen Kanal an → bleibt angepasst, 18+ des Clubs setzt sich trotzdem durch
vo_channel_save(['id' => $byRef['club|' . $cA]['id'], 'name' => 'Neon (angepasst)', 'see' => 'gn_club_' . $cA . ', gn_role_' . $rStaff, 'speak' => '', 'moderate' => 'gn_club_' . $cA . '_mod', 'position' => 5]);
$cdb->prepare('UPDATE clubs SET adult = 1, name = ? WHERE id = ?')->execute(['Neon Neu', $cA]);
vo_auto_sync();
$cc = vo_channel($byRef['club|' . $cA]['id']);
t($cc['custom'] === 1 && $cc['name'] === 'Neon (angepasst)' && $cc['adult'] === 1, 'angepasster Auto-Kanal behält Name/Rechte, wird aber 18+, wenn der Club 18+ wird');
$cdb->prepare('UPDATE clubs SET adult = 0, name = ? WHERE id = ?')->execute(['Neon Club', $cA]);
$db->prepare('UPDATE voice_channels SET adult = 0, custom = 0 WHERE id = ?')->execute([$cc['id']]);
vo_auto_sync();

// ---------- eigene Kanäle ----------
$mGen = vo_channel_save(['name' => 'Stammtisch', 'kind' => 'manual', 'see' => '', 'position' => 1]);
$mStaff = vo_channel_save(['name' => 'Team intern', 'kind' => 'manual', 'see' => 'gn_role_' . $rStaff . ' gn_admin', 'speak' => 'gn_role_' . $rStaff]);
$mSub = vo_channel_save(['name' => 'Team Unterraum', 'kind' => 'manual', 'parent' => $mStaff, 'see' => '']);
$mAdult = vo_channel_save(['name' => 'After Dark', 'kind' => 'adult', 'see' => '']);
$mAdultSub = vo_channel_save(['name' => 'Hinterzimmer', 'kind' => 'manual', 'parent' => $mAdult, 'see' => '']);
$mBad = vo_channel_save(['name' => 'Komisch', 'kind' => 'manual', 'see' => 'gn_user, ROOT, @all, gn_ok_1, ' . str_repeat('x', 80)]);
t(vo_channel($mBad)['see'] === ['gn_user', 'gn_ok_1'], 'Gruppenlisten: nur gn_[a-z0-9_]-Namen werden übernommen');
t(vo_channel($mAdult)['adult'] === 1 && vo_is_adult(vo_channel($mAdultSub), vo_channels_all()), '18+-Kanal; Unterkanal erbt 18+');
t(thrown(fn() => vo_channel_save(['name' => 'Club von Hand', 'kind' => 'club'])) !== '', 'Club-/Rollen-/Gruppen-Kanäle nicht von Hand anlegbar');
t(thrown(fn() => vo_channel_save(['id' => $mStaff, 'name' => 'Team intern', 'parent' => $mSub])) !== '', 'Kreis im Kanalbaum wird abgelehnt');
t(thrown(fn() => vo_channel_save(['name' => '   '])) !== '', 'leerer Name wird abgelehnt');

// ---------- Sichtbarkeit (voice/channels) ----------
$names = fn(array $r) => array_column($r['channels'], 'name');
$vp = vo_channels_for($user('plain'));
t($vp['view'] === 'self' && in_array('GhostNode', $names($vp), true) && in_array('Stammtisch', $names($vp), true), 'normales Mitglied: allgemeine Kanäle');
t(!array_intersect(['Neon Club', 'Velvet Lounge', 'Team intern', 'Team Unterraum', 'Ghost Crew', 'After Dark', 'Hinterzimmer'], $names($vp)), 'normales Mitglied sieht keine fremden Club-/Gruppen-/Rollen-Kanäle und kein 18+');
t(in_array(vo_channel($byRef['role|' . $rMember]['id'])['name'], $names($vp), true) && !in_array(vo_channel($byRef['role|' . $rStaff]['id'])['name'], $names($vp), true), 'eigener Rollen-Kanal sichtbar, fremder nicht');
$vc = vo_channels_for($user('clubber'));
t(in_array('Neon Club', $names($vc), true) && in_array('Ghost Crew', $names($vc), true) && !in_array('Velvet Lounge', $names($vc), true), 'Club-Mitglied: eigener Club + eigene VRChat-Gruppe, nicht der fremde (18+-)Club');
$vs = vo_channels_for($user('staff'));
t(in_array('Team intern', $names($vs), true) && in_array('Team Unterraum', $names($vs), true), 'Rollen-Kanal + Unterkanal für die Rolle');
t(!in_array('Team Unterraum', $names($vp), true), 'Unterkanal eines unsichtbaren Kanals bleibt unsichtbar (Traverse)');
$va = vo_channels_for($user('adult'));
t(in_array('After Dark', $names($va), true) && in_array('Hinterzimmer', $names($va), true) && in_array('Velvet Lounge', $names($va), true), 'Verified 18+ mit NSFW: 18+-Kanäle sichtbar');
$adultFlags = array_column($va['channels'], 'adult', 'name');
t($adultFlags['After Dark'] === true && $adultFlags['Hinterzimmer'] === true && $adultFlags['GhostNode'] === false && $va['adult_allowed'] === true, '18+-Markierung (auch geerbt) in der Antwort');
t(!in_array('After Dark', $names(vo_channels_for($user('agenonsfw'))), true), 'Verified 18+ ohne NSFW-Freigabe: kein 18+-Kanal');
t(!in_array('After Dark', $names(vo_channels_for($user('banned'))), true), 'gesperrtes Nexus-Konto: kein 18+-Kanal');
$row = $vc['channels'][0];
t(!array_diff(['id', 'mumble_id', 'name', 'kind', 'adult', 'position', 'parent'], array_keys($row)) && in_array($row['kind'], ['public', 'club', 'vrcgroup', 'role', 'adult', 'manual'], true), 'Antwortformat passt zur App (mumble_id, name, kind, adult, position)');
$sp = array_column($vs['channels'], 'can_speak', 'name');
t($sp['Team intern'] === true && array_column($vc['channels'], 'can_speak', 'name')['Neon Club'] === true, 'Sprechrecht je Kanal');
t(thrown(fn() => vo_channels_for($user('plain'), 'all'), 403) !== '', 'Admin-Sicht „all“ nur mit voice.admin (sonst 403)');
$vall = vo_channels_for($user('vadmin'));
t($vall['view'] === 'all' && in_array('Team intern', $names($vall), true) && !in_array('Velvet Lounge', $names($vall), true) && !in_array('After Dark', $names($vall), true), 'Voice-Admin: Standard „alle Kanäle“ – 18+ aber nur mit eigener Freigabe');
$vown = vo_channels_for($user('owner'));
t(in_array('After Dark', $names($vown), true) && in_array('Velvet Lounge', $names($vown), true), 'Admin mit eigener 18+-Freigabe: alle Kanäle inkl. 18+');
t(!in_array('Team intern', $names(vo_channels_for($user('vadmin'), 'member')), true) && in_array('Team intern', $names(vo_channels_for($user('vadmin'), 'role:' . $rStaff)), true), 'Admin-Sichten „normales Mitglied“ / „Rolle X“');
t(in_array('Neon Club', $names(vo_channels_for($user('vadmin'), 'club:' . $cA)), true) && !in_array('Neon Club', $names(vo_channels_for($user('vadmin'), 'club:' . $cX)), true), 'Admin-Sicht „Club-Mitglied Y“');
t(in_array('Ghost Crew', $names(vo_channels_for($user('vadmin'), 'vrcgroup:grp_11111111-2222-3333-4444-555555555555')), true), 'Admin-Sicht „VRChat-Gruppe“');
t(thrown(fn() => vo_channels_for($user('vadmin'), 'quatsch'), 400) !== '', 'unbekannte Sicht: 400');
$db->prepare('UPDATE voice_channels SET archived = 1 WHERE id = ?')->execute([$mGen]);
t(!in_array('Stammtisch', $names(vo_channels_for($user('vadmin'))), true), 'archivierte Kanäle sind für niemanden sichtbar');
$db->prepare('UPDATE voice_channels SET archived = 0 WHERE id = ?')->execute([$mGen]);

// ---------- Token ----------
putenv('GN_VOICE_HOST');
t(str_contains(thrown(fn() => vo_issue($user('plain')), 503), 'nicht eingerichtet'), 'ohne Sprach-Host: 503 „nicht eingerichtet“');
putenv('GN_VOICE_HOST=' . $HOST);
vo_set(['enabled' => '0']); t(str_contains(thrown(fn() => vo_issue($user('plain')), 503), 'ausgeschaltet'), 'Sprachräume aus: 503'); vo_set(['enabled' => '1']);
$tok = vo_issue($user('adult'));
t($tok['host'] === $HOST && $tok['port'] === 64738 && $tok['ttl'] === 120 && abs($tok['expires'] - (time() + 120)) <= 2 && $tok['panic_default'] === 'mute', 'Antwort: host, port, ttl 120 s, expires, panic_default');
t(preg_match('/^gnv1\.[A-Za-z0-9_-]{8,3000}\.[A-Za-z0-9_-]{16,200}$/', $tok['password']) === 1 && $tok['username'] !== '', 'Token-Format wie in der App geprüft (PW_RX in backend/voice2.js)');
$p = vo_token_verify($tok['password'], $AUTH, $HOST);
t(is_array($p) && $p['uid'] === $U['adult'] && $p['aud'] === $HOST && $p['exp'] - $p['iat'] === 120 && in_array('gn_v18', $p['groups'], true) && strlen(vo_b64u_dec($p['jti'])) === 16, 'Payload: uid, aud = Host, exp = iat + 120, Gruppen, jti 16 Byte');
t(vo_token_verify($tok['password'], $AUTH, 'other.host') === null, 'an den Host gebunden (aud)');
t(vo_token_verify($tok['password'], $AUTH, $HOST, time() + 121) === null, 'nach 120 s ungültig');
t(vo_token_verify($tok['password'], $SYNC, $HOST) === null, 'falscher Schlüssel → ungültig');
[$h0, $pl, $mac] = explode('.', $tok['password']);
$evil = json_decode(vo_b64u_dec($pl), true); $evil['groups'][] = 'gn_admin';
t(vo_token_verify('gnv1.' . vo_b64u(json_encode($evil)) . '.' . $mac, $AUTH, $HOST) === null, 'veränderter Payload (mehr Gruppen) → MAC passt nicht');
t(!in_array('gn_v18', (array)vo_token_verify(vo_issue($user('plain'))['password'], $AUTH, $HOST)['groups'], true), 'ohne Freigabe kein gn_v18 im Token');
$pw = vo_token_verify(vo_issue($user('adult'), ['no_adult' => true])['password'], $AUTH, $HOST);
t(is_array($pw) && !in_array('gn_v18', $pw['groups'], true) && in_array('gn_user', $pw['groups'], true), 'no_adult (GhostVoice Web): Verified 18+ bekommt trotzdem kein gn_v18');
$rows = $db->query('SELECT * FROM voice_tokens')->fetchAll(PDO::FETCH_ASSOC);
$dump = json_encode($rows) . json_encode($db->query('SELECT * FROM voice_audit')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC))
      . json_encode($db->query('SELECT * FROM voice_settings')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query("SELECT * FROM settings")->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, $tok['password']) && !str_contains($dump, $mac) && !str_contains($dump, $p['jti']) && !str_contains($dump, $AUTH) && !str_contains($dump, $SYNC), 'weder Token, MAC, jti noch Schlüssel in Datenbank oder Protokoll');
t(count(array_filter($rows, fn($r) => $r['jti_hash'] === hash('sha256', $p['jti']) && (int)$r['user_id'] === $U['adult'] && $r['host'] === $HOST && (int)$r['used'] === 0)) === 1, 'gespeichert: nur SHA-256 der jti, Konto, Host, Ablauf, unbenutzt');
// einmalig: consume
$c1 = vo_sync_post(['op' => 'consume', 'jti' => $p['jti'], 'uid' => $U['adult']]);
$c2 = vo_sync_post(['op' => 'consume', 'jti' => $p['jti'], 'uid' => $U['adult']]);
t($c1 === ['ok' => true] && $c2 === ['ok' => false], 'Token nur einmal einlösbar (consume)');
$p2 = vo_token_verify(vo_issue($user('adult'))['password'], $AUTH, $HOST);
t(vo_sync_post(['op' => 'consume', 'jti' => $p2['jti'], 'uid' => $U['plain']]) === ['ok' => false], 'consume nur für das eigene Konto');
$db->prepare('UPDATE voice_tokens SET expires = ? WHERE jti_hash = ?')->execute([time() - 1, hash('sha256', $p2['jti'])]);
t(vo_sync_post(['op' => 'consume', 'jti' => $p2['jti'], 'uid' => $U['adult']]) === ['ok' => false], 'abgelaufenes Token nicht einlösbar');
// Rate-Limit
vo_set(['token_rate' => '3']);
// Die Bremse (nw_rate_over) zählt je Uhr-Minute: wechselt die Minute mitten in der Reihe, beginnt der Zähler neu → Reihe mit leerem Zähler wiederholen
do {
    foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f);
    $minute = intdiv(time(), 60);
    $codes = []; for ($i = 0; $i < 5; $i++) $codes[] = thrown(fn() => vo_issue($user('mod')), 429) !== '' ? 429 : 200;
} while (intdiv(time(), 60) !== $minute);
t($codes === [200, 200, 200, 429, 429], 'Rate-Limit je Konto (3/min eingestellt): ' . implode(',', $codes));
t(thrown(fn() => vo_issue($user('staff'))) === '', 'Rate-Limit gilt je Konto, nicht für alle');
vo_set(['token_rate' => '10']);
// gesperrtes Konto
$inactive = $user('staff'); $inactive['active'] = 0;
t(thrown(fn() => vo_issue($inactive), 403) !== '', 'gesperrtes GhostID bekommt kein Token');
// zu viele Gruppen → Payload begrenzt, nie mehr Rechte
$many = []; for ($i = 0; $i < 150; $i++) $many[] = ['groupId' => sprintf('grp_%08x-2222-3333-4444-555555555555', $i), 'name' => 'G' . $i];
$GLOBALS['__vo_vrc_groups'] = fn(int $uid) => $many;
vo_vrcgroups_refresh($U['clubber']);
$big = vo_issue($user('clubber'));
$pb = vo_token_verify($big['password'], $AUTH, $HOST);
t(strlen(explode('.', $big['password'])[1]) <= 3000 && in_array('gn_user', $pb['groups'], true) && in_array('gn_club_' . $cA, $pb['groups'], true), 'viele VRChat-Gruppen: Payload ≤ 3000 Zeichen, Grund-/Club-Gruppen bleiben');

// ---------- Abgleich (voice/sync) ----------
$x = vo_sync_export();
t($x['server']['guests'] === false && $x['server']['host'] === $HOST && $x['server']['uid_offset'] === VO_UID_OFFSET && $x['server']['panic_default'] === 'mute', 'Abgleich: Server-Einstellungen, Gäste aus');
$ch = []; foreach ($x['channels'] as $c) $ch[$c['id']] = $c;
t($ch[$mAdult]['server_name'] === 'R-' . $mAdult && $ch[$mAdultSub]['server_name'] === 'R-' . $mAdultSub && $ch[$mAdult]['acl']['require'] === ['gn_v18'] && $ch[$mAdultSub]['acl']['require'] === ['gn_v18'], '18+-Kanäle am Server neutral benannt und nur mit gn_v18 (auch Unterkanäle)');
t(in_array('gn_admin', $ch[$mStaff]['acl']['enter'], true) && in_array('gn_role_' . $rStaff, $ch[$mStaff]['acl']['enter'], true) && !in_array('gn_user', $ch[$mStaff]['acl']['enter'], true), 'ACL: Rollen-Kanal nur Rolle + gn_admin');
t($ch[$mGen]['acl']['enter'] === ['gn_user', 'gn_admin'] && in_array('gn_mod', $ch[$mGen]['acl']['moderate'], true), 'ACL: leeres „sehen“ = gn_user; Moderation immer gn_mod/gn_admin');
$uids = array_column($x['users'], 'groups', 'uid');
t(isset($uids[$U['adult']]) && in_array('gn_v18', $uids[$U['adult']], true) && array_column($x['users'], 'mumble_uid', 'uid')[$U['adult']] === VO_UID_OFFSET + $U['adult'], 'Abgleich: Gruppen je Person (mumble_uid = Versatz + ID)');
t(isset($x['groups']['gn_club_' . $cA], $x['groups']['gn_role_' . $rStaff], $x['groups']['gn_v18']), 'Abgleich: Gruppen-Beschreibungen');
t(!str_contains(json_encode($x), $AUTH) && !str_contains(json_encode($x), $SYNC) && !str_contains(json_encode($x), 'gnv1.'), 'Abgleich enthält weder Schlüssel noch Tokens');
$m = vo_sync_post(['op' => 'map', 'map' => [['id' => $mGen, 'mumble_id' => 7], ['id' => $mStaff, 'mumble_id' => 8], ['id' => $mSub, 'mumble_id' => 9], ['id' => 999999, 'mumble_id' => 1]]]);
t($m['updated'] === 3 && vo_channel($mGen)['mumble_id'] === 7, 'map: Mumble-Kanal-IDs übernommen');
$sub = array_values(array_filter(vo_channels_for($user('staff'))['channels'], fn($c) => $c['id'] === $mSub))[0] ?? [];
t(($sub['mumble_id'] ?? 0) === 9 && ($sub['parent_mumble_id'] ?? 0) === 8, 'voice/channels liefert mumble_id + parent_mumble_id');
t(thrown(fn() => vo_sync_post(['op' => 'drop'])) !== '', 'unbekannte Abgleich-Aktion: Fehler');
// Signatur (in-process)
$_SERVER['HTTP_X_GN_VOICE_TIME'] = (string)time();
$_SERVER['HTTP_X_GN_VOICE_SIGNATURE'] = vo_sync_sign($SYNC, $_SERVER['HTTP_X_GN_VOICE_TIME'], 'GET', 'voice/sync', '');
t(thrown(fn() => vo_sync_auth('GET', 'voice/sync', '')) === '', 'Signatur richtig → erlaubt');
t(thrown(fn() => vo_sync_auth('POST', 'voice/sync', '{}'), 401) !== '', 'Signatur über andere Methode/Inhalt → 401');
$_SERVER['HTTP_X_GN_VOICE_TIME'] = (string)(time() - 400);
$_SERVER['HTTP_X_GN_VOICE_SIGNATURE'] = vo_sync_sign($SYNC, $_SERVER['HTTP_X_GN_VOICE_TIME'], 'GET', 'voice/sync', '');
t(thrown(fn() => vo_sync_auth('GET', 'voice/sync', ''), 401) !== '', 'alte Zeit (> 5 min) → 401');
$_SERVER['HTTP_X_GN_VOICE_TIME'] = (string)time();
$_SERVER['HTTP_X_GN_VOICE_SIGNATURE'] = vo_sync_sign($AUTH, $_SERVER['HTTP_X_GN_VOICE_TIME'], 'GET', 'voice/sync', '');
t(thrown(fn() => vo_sync_auth('GET', 'voice/sync', ''), 401) !== '', 'mit dem Token-Schlüssel signiert → 401 (eigener Abgleich-Schlüssel)');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_X_GN_VOICE_SIGNATURE'] = vo_sync_sign($SYNC, $_SERVER['HTTP_X_GN_VOICE_TIME'], 'GET', 'voice/sync', '');
t(thrown(fn() => vo_sync_auth('GET', 'voice/sync', ''), 403) !== '', 'fremde Adresse → 403');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
putenv('GN_VOICE_SYNC_SECRET=' . $AUTH);
t(thrown(fn() => vo_sync_auth('GET', 'voice/sync', ''), 503) !== '', 'gleicher Schlüssel für Token und Abgleich → abgelehnt');
putenv('GN_VOICE_SYNC_SECRET=' . $SYNC);
unset($_SERVER['HTTP_X_GN_VOICE_TIME'], $_SERVER['HTTP_X_GN_VOICE_SIGNATURE']);

// ---------- Aufräumen (Aufgabe) ----------
$db->prepare('INSERT INTO voice_tokens (jti_hash, user_id, host, created, expires, used) VALUES (?, ?, ?, ?, ?, 0)')->execute([hash('sha256', 'alt'), $U['plain'], $HOST, time() - 3 * 86400, time() - 2 * 86400]);
$before = vo_token_stats()['total'];
$GLOBALS['__vo_vrc_groups'] = function (int $uid) { throw new RuntimeException('VRChat nicht erreichbar (Mock)'); };
$res = vo_task();
t(vo_token_stats()['total'] === $before - 1 && str_contains($res, '1 alte Tokens gelöscht'), 'Aufgabe „voice“: alte Tokens gelöscht (' . $res . ')');
t(task_run('voice') !== '', 'Aufgabe über den Aufgabenplaner (cron.php --task=voice) aufrufbar');
$open = vo_token_stats()['open'];
t(vo_tokens_revoke_open() === $open && vo_token_stats()['open'] === 0, 'offene Tokens widerrufen');

// ---------- Admin-Karte ----------
t(str_contains(admin_voice_post('vo_settings_save', ['enabled' => '1', 'host' => 'voice.example.org', 'port' => '64739', 'panic_default' => 'disconnect', 'auto_club' => '1', 'auto_vrcgroup' => '1', 'auto_role' => '1',
    'vrcgroup_min' => '3', 'welcome' => "Hallo\x07 Welt", 'bandwidth' => '64000', 'max_users' => '50', 'token_rate' => '9', 'sync_ips' => '127.0.0.1, kaputt, ::1', 'foreign_clients' => 'none', 'guests' => '1']), 'gespeichert'), 'Admin: Einstellungen speichern');
$s = vo_settings();
t($s['port'] === '64739' && $s['panic_default'] === 'disconnect' && $s['welcome'] === 'Hallo Welt' && $s['sync_ips'] === '127.0.0.1,::1' && $s['foreign_clients'] === 'none' && $s['vrcgroup_min'] === '3' && !isset($s['guests']), 'Werte geprüft gespeichert (ungültige IP verworfen, Steuerzeichen raus, Gäste nicht speicherbar)');
t(vo_host() === $HOST, 'GN_VOICE_HOST hat Vorrang vor der Admin-Adresse');
t(thrown(fn() => admin_voice_post('vo_settings_save', ['port' => '70000'])) !== '' && thrown(fn() => admin_voice_post('vo_settings_save', ['host' => 'böse host/x'])) !== '', 'ungültiger Port/Host abgelehnt');
vo_set(['panic_default' => 'mute', 'port' => '64738']);
t(thrown(fn() => admin_voice_post('vo_channel_delete', ['id' => $mGen, 'confirm' => 'falsch'])) !== '', 'Löschen nur mit eingetipptem Namen');
t(thrown(fn() => admin_voice_post('vo_channel_delete', ['id' => $byRef['public|lobby']['id'], 'confirm' => 'GhostNode'])) !== '', 'aktiver automatischer Kanal lässt sich nicht löschen');
admin_voice_post('vo_channel_delete', ['id' => $mStaff, 'confirm' => 'Team intern']);
t(vo_channel($mStaff) === null && vo_channel($mSub)['parent'] === 0, 'Kanal gelöscht, Unterkanal rückt hoch');
t(str_contains(admin_voice_post('vo_auto_run', []), 'abgeglichen') && str_contains(admin_voice_post('vo_tokens_cleanup', []), 'gelöscht'), 'Admin: Abgleich + Aufräumen per Knopf');
$_GET['vview'] = 'member';
ob_start(); admin_voice_view(); $html = ob_get_clean();
t(str_contains($html, 'Sprachräume') && str_contains($html, 'Neuer Kanal') && str_contains($html, 'Ansicht als') && str_contains($html, 'Gäste ohne Konto') && str_contains($html, 'immer aus') && str_contains($html, 'sz-xl'), 'Admin-Karte: Status, Einstellungen, Kanäle, Admin-Sichten, Tokens (Masonry-Karten)');
t(!str_contains($html, $AUTH) && !str_contains($html, $SYNC) && !str_contains($html, 'gnv1.') && !preg_match('/[0-9a-f]{64}/', $html), 'Admin-Karte zeigt nie Schlüssel, Tokens oder Hashes');
t(!str_contains($html, '<b>' . "\x01") && !str_contains($html, '<script'), 'Namen escaped');
unset($_GET['vview']);

// ---------- über HTTP: api.php mit Bearer gno_ ----------
oa_schema();
$app = oa_app_by_client(OA_APPS_CLIENT);
$db->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created) VALUES (0, ?, ?, \'\', ?, \'\', ?)')->execute(['Fremde App', 'gnc_' . bin2hex(random_bytes(12)), '["https://x.example/cb"]', time()]);
$other = (int)$db->lastInsertId();
$mkkey = function (int $uid, string $prefix, string $scopes, ?int $appId) use ($db) {
    $k = $prefix . bin2hex(random_bytes(20));
    $db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')->execute([$uid, 'Test', substr($k, 0, 10), hash('sha256', $k), $scopes, time()]);
    $kid = (int)$db->lastInsertId();
    if ($appId) $db->prepare('INSERT INTO oauth_grants (user_id, app_id, key_id, scopes, created) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $appId, $kid, $scopes, time()]);
    return $k;
};
$K = ['clubber' => $mkkey($U['clubber'], 'gno_', 'read,admin', (int)$app['id']), 'adult' => $mkkey($U['adult'], 'gno_', 'read', (int)$app['id']), 'gnk' => $mkkey($U['plain'], 'gnk_', 'read', null),
      'other' => $mkkey($U['plain'], 'gno_', 'read', $other), 'noread' => $mkkey($U['plain'], 'gno_', 'community', (int)$app['id']), 'banned' => $mkkey($U['staff'], 'gno_', 'read', (int)$app['id'])];
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['staff']]);

file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . '); require "api.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), ['GN_VOICE_AUTH_SECRET' => $AUTH, 'GN_VOICE_SYNC_SECRET' => $SYNC, 'GN_VOICE_HOST' => $HOST, 'GN_VOICE_KEYS_FILE' => $tmp . '/none.json']);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function call(string $method, string $r, ?string $bearer, string $body = '', array $hdr = []): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . '/api.php?r=' . $r);
    $h = array_merge(['Accept: application/json'], $bearer ? ['Authorization: Bearer ' . $bearer] : [], $body !== '' ? ['Content-Type: application/json'] : [], $hdr);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 20] + ($method === 'POST' ? [CURLOPT_POSTFIELDS => $body] : []));
    $raw = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $d = json_decode($raw, true);
    return (is_array($d) ? $d : ['error' => 'kein JSON: ' . substr($raw, 0, 200)]) + ['_code' => $code, '_raw' => $raw];
}
$signed = function (string $method, string $body = '') use ($SYNC) { $ts = (string)time(); return ['X-GN-Voice-Time: ' . $ts, 'X-GN-Voice-Signature: ' . vo_sync_sign($SYNC, $ts, $method, 'voice/sync', $body)]; };
try {
    $r = call('POST', 'voice/token', $K['adult'], '{}');
    t($r['_code'] === 200 && preg_match('/^gnv1\./', (string)($r['password'] ?? '')) && $r['host'] === $HOST && $r['port'] === 64738 && $r['panic_default'] === 'mute', 'HTTP POST voice/token mit gno_ der VRC-Nexus-App: 200 + Token');
    t(is_array(vo_token_verify((string)$r['password'], $AUTH, $HOST)), 'HTTP-Token mit dem Server-Schlüssel prüfbar');
    $r = call('POST', 'voice/token', null, '{}');
    t($r['_code'] === 401 && str_contains((string)$r['error'], 'GhostID') && !isset($r['password']), 'ohne Konto (Gast): 401 mit deutscher Meldung');
    $r = call('POST', 'voice/token', $K['gnk'], '{}');
    t($r['_code'] === 403 && !isset($r['password']), 'eigener API-Schlüssel (gnk_): 403');
    $r = call('POST', 'voice/token', $K['other'], '{}');
    t($r['_code'] === 403 && str_contains((string)$r['error'], 'VRC-Nexus-App'), 'gno_ einer fremden OAuth-App: 403');
    $r = call('POST', 'voice/token', $K['noread'], '{}');
    t($r['_code'] === 403, 'gno_ ohne Recht „read“: 403');
    $r = call('POST', 'voice/token', $K['banned'], '{}');
    t($r['_code'] === 403 && !isset($r['password']), 'gesperrtes Konto: 403');
    $r = call('POST', 'voice/token', 'gno_' . str_repeat('0', 40), '{}');
    t($r['_code'] === 401, 'unbekanntes Token: 401');
    $r = call('GET', 'voice/token', $K['adult']);
    t($r['_code'] === 404 && !isset($r['password']), 'GET voice/token gibt es nicht (nur POST)');
    $r = call('GET', 'voice/channels', $K['clubber']);
    $nm = array_column($r['channels'] ?? [], 'name');
    t($r['_code'] === 200 && in_array('Neon Club', $nm, true) && !in_array('After Dark', $nm, true) && !in_array('Velvet Lounge', $nm, true) && $r['view'] === 'self', 'HTTP GET voice/channels: nur eigene Kanäle, kein 18+');
    $r = call('GET', 'voice/channels&view=all', $K['clubber']);
    t($r['_code'] === 403, 'HTTP: ?view=all ohne voice.admin → 403');
    $r = call('GET', 'voice/channels', $K['adult']);
    t(in_array('After Dark', array_column($r['channels'] ?? [], 'name'), true), 'HTTP: Verified 18+ mit NSFW sieht 18+');
    $r = call('GET', 'voice/channels', null);
    t($r['_code'] === 401 && !isset($r['channels']), 'HTTP: Kanalliste ohne Konto → 401');
    $r = call('GET', 'voice/sync', null, '', $signed('GET'));
    t($r['_code'] === 200 && isset($r['channels'], $r['server'], $r['users']) && $r['server']['guests'] === false, 'HTTP GET voice/sync mit Signatur: 200');
    $r = call('GET', 'voice/sync', null);
    t($r['_code'] === 401 && !isset($r['channels']), 'HTTP voice/sync ohne Signatur: 401');
    $r = call('GET', 'voice/sync', $K['clubber']);
    t($r['_code'] === 401 && !isset($r['channels']), 'HTTP voice/sync mit App-Token statt Signatur: 401');
    $b = json_encode(['op' => 'map', 'map' => [['id' => $mGen, 'mumble_id' => 17]]]);
    $r = call('POST', 'voice/sync', null, $b, $signed('POST', $b));
    t($r['_code'] === 200 && ($r['updated'] ?? 0) === 1 && vo_channel($mGen)['mumble_id'] === 17, 'HTTP POST voice/sync map');
    $r = call('POST', 'voice/sync', null, $b . ' ', $signed('POST', $b));
    t($r['_code'] === 401, 'HTTP POST voice/sync: veränderter Inhalt → 401');
    // Anmeldespitze: der Authenticator ruft consume je Anmeldung – eigener Topf (600/min) statt des allgemeinen Limits ohne Schlüssel (30/min)
    $codes = [];
    for ($i = 0; $i < 35; $i++) { $b = json_encode(['op' => 'consume', 'jti' => vo_b64u(random_bytes(16)), 'uid' => 1]); $codes[] = call('POST', 'voice/sync', null, $b, $signed('POST', $b))['_code']; }
    t(!in_array(429, $codes, true) && count(array_unique($codes)) === 1 && $codes[0] === 200, 'HTTP: 35 consume-Aufrufe in einer Minute ohne 429 (eigenes Limit für voice/sync)');
    vo_set(['token_rate' => '2']);
    do {   // wie oben: die Reihe muss in EINE Uhr-Minute fallen
        foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f);
        $minute = intdiv(time(), 60);
        $codes = []; for ($i = 0; $i < 4; $i++) $codes[] = call('POST', 'voice/token', $K['clubber'], '{}')['_code'];
    } while (intdiv(time(), 60) !== $minute);
    t(in_array(429, $codes, true) && $codes[0] === 200, 'HTTP: Rate-Limit je Konto → 429 (' . implode(',', $codes) . ')');
    $log = (string)@file_get_contents($tmp . '/srv.log');
    t(!str_contains($log, 'gnv1.') && !str_contains($log, $AUTH), 'Server-Protokoll ohne Tokens/Schlüssel');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
