<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für das GhostNode-Gruppenkonto (inc/modules/vrcgruppe.php, inc/admin/vrcgruppe_tab.php, Aufgabe „vrcgruppe“).
 * NUR mit einer VRChat-Attrappe ($GLOBALS['__vg_transport']) – nie echte Konten, kein Netz.
 * Geprüft: Passwort nie gespeichert (Datenbank, Dateien, Sitzung), Cookie verschlüsselt, nur Besitzerin + Step-up, Admins nur lesen,
 * nie über die Admin-App, Hauptkonto/Gruppenbesitzer abgelehnt, Kriterien (nur eindeutige Treffer annehmen, nie ablehnen), 18+ nur bei
 * ausdrücklicher 18+-Gruppe, Pause bei Not-Aus/Wartung, Events idempotent inkl. Ändern/Absagen, Ankündigungen (Grenze, nie 18+),
 * Rückzug bei 429, Budget (atomar, Rücklage für Moderation), Sitzung abgelaufen → Pause + einmalige Meldung, Moderation mit Rechten/Schutz/
 * Einmal-Schlüssel/Protokoll, 18+-Gruppe nur mit Verified 18+ (auch von Hand), freigegebener Event-Text, Aufräumen auch bei Not-Aus,
 * Beiträge vor dem Senden neu geprüft und nie doppelt, Cookie nur mit echter Verschlüsselung.
 *   php tools/tests/vrcgruppe_test.php            (SQLite)
 *   php my.php tools/tests/vrcgruppe_test.php     (gleiche Tests gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvg-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
require_once __DIR__ . '/../../inc/modules/nexusacct.php';
require_once __DIR__ . '/../../inc/modules/calendar.php';
require_once __DIR__ . '/../../inc/modules/clubs.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/vrcgruppe_tab.php';
require_once __DIR__ . '/../../inc/admin/nav.php';

session_save_path($tmp); session_name('GNVGTEST'); session_start(); ob_start();
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$throws = function (callable $f, string $part = '') { try { $f(); return false; } catch (Throwable $e) { return $part === '' || mb_stripos($e->getMessage(), $part) !== false; } };
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$root = dirname(__DIR__, 2);

// ---------------------------------------------------------------- VRChat-Attrappe
$PW_VRC = 'Gruppen-Geheimnis-9f3K!x';   // darf nirgends gespeichert landen
$AUTHC = 'authcookie_' . bin2hex(random_bytes(8));
$GACC = 'usr_aaaaaaaa-1111-2222-3333-444444444444';   // Gruppenkonto
$MAIN = 'usr_bbbbbbbb-1111-2222-3333-444444444444';   // Hauptkonto der Besitzerin
$GID  = 'grp_cccccccc-1111-2222-3333-444444444444';
$M = ['calls' => [], 'mode' => '', 'verified' => false, 'owner' => $MAIN, 'requests' => [], 'profiles' => [], 'events' => [], 'posts' => [], 'members' => [], 'bans' => [], 'logins' => [$GACC => 'grp', $MAIN => 'main']];
$GLOBALS['__vg_transport'] = function (array &$cookies, string $method, string $path, array $query, $body, array $headers) use (&$M, $PW_VRC, $AUTHC, $GACC, $MAIN, $GID) {
    $M['calls'][] = [$method, $path, $body];
    if ($M['mode'] === '429') return [429, ['error' => ['message' => 'slow down']]];
    if ($M['mode'] === 'timeout' && strpos($path, '/posts') !== false) throw new RuntimeException('VRChat ist nicht erreichbar (Operation timed out).');
    if ($M['mode'] === 'postfail' && strpos($path, '/posts') !== false) return [400, ['error' => ['message' => 'bad request']]];
    if ($M['mode'] === 'delfail' && $method === 'DELETE' && strpos($path, '/calendar/') === 0) return [500, ['error' => ['message' => 'Nicht gefunden (Text täuscht)']]];
    if ($M['mode'] === 'del404' && $method === 'DELETE' && strpos($path, '/calendar/') === 0) return [404, ['error' => ['message' => 'gone']]];
    $authed = ($cookies['auth'] ?? '') === $AUTHC && $M['mode'] !== '401';
    if ($path === '/auth/user') {
        foreach ($headers as $h) if (stripos($h, 'Authorization: Basic ') === 0) {
            [$usr, $pw] = array_map('rawurldecode', explode(':', base64_decode(substr($h, 21)), 2));
            if ($pw !== $PW_VRC) return [401, ['error' => ['message' => 'Invalid Username/Email or Password']]];
            $cookies['auth'] = $AUTHC; $M['who'] = $usr === 'main' ? $MAIN : $GACC; $M['verified'] = false;
            return [200, ['requiresTwoFactorAuth' => ['totp', 'otp']]];
        }
        if (!$authed || !$M['verified']) return [401, ['error' => ['message' => 'Missing Credentials']]];
        return [200, ['id' => $M['who'], 'displayName' => $M['who'] === $MAIN ? 'Hauptkonto' : 'GhostNode-Gruppe']];
    }
    if ($path === '/auth/twofactorauth/totp/verify') { if (($body['code'] ?? '') !== '123456') return [400, ['verified' => false]]; $M['verified'] = true; $cookies['twoFactorAuth'] = 'tfa_' . substr($AUTHC, -6); return [200, ['verified' => true]]; }
    if (!$authed) return [401, ['error' => ['message' => 'Missing Credentials']]];
    if ($path === '/logout') return [200, ['success' => true]];
    $g = '/groups/' . $GID;
    if ($method === 'GET' && $path === $g) return [200, ['id' => $GID, 'name' => 'GhostNode Labs', 'ownerId' => $M['owner'], 'myMember' => ['permissions' => ['group-invites-manage', 'group-members-remove', 'group-calendar-manage', 'group-announcement-manage']]]];
    if ($method === 'GET' && $path === $g . '/requests') return [200, array_values($M['requests'])];
    if ($method === 'PUT' && preg_match('#^' . $g . '/requests/(.+)$#', $path, $m)) { unset($M['requests'][$m[1]]); return [200, []]; }
    if ($method === 'GET' && preg_match('#^/users/(.+)$#', $path, $m)) return isset($M['profiles'][$m[1]]) ? [200, $M['profiles'][$m[1]]] : [404, null];
    if ($method === 'GET' && $path === $g . '/members') return [200, $M['members']];
    if ($method === 'GET' && $path === $g . '/bans') return [200, $M['bans']];
    if ($method === 'GET' && $path === $g . '/auditLogs') return [200, ['results' => [['created_at' => '2026-12-01T10:00:00Z', 'eventType' => 'group.user.ban', 'actorDisplayName' => 'Mod', 'description' => 'banned x']], 'hasNext' => false, 'totalCount' => 1]];
    if ($method === 'DELETE' && preg_match('#^' . $g . '/members/(.+)$#', $path)) return [200, []];
    if ($method === 'POST' && $path === $g . '/bans') return [200, ['userId' => $body['userId']]];
    if ($method === 'DELETE' && preg_match('#^' . $g . '/bans/(.+)$#', $path)) return [200, []];
    if ($method === 'POST' && $path === '/calendar/' . $GID . '/event') { $id = sprintf('cal_%08x-0000-4000-8000-%012x', count($M['events']) + 1, random_int(0, 0xffffff)); $M['events'][$id] = $body; return [200, ['id' => $id] + $body]; }
    if ($method === 'PUT' && preg_match('#^/calendar/' . $GID . '/(cal_[^/]+)/event$#', $path, $m)) { if (!isset($M['events'][$m[1]])) return [404, null]; $M['events'][$m[1]] = $body; return [200, $body]; }
    if ($method === 'DELETE' && preg_match('#^/calendar/' . $GID . '/(cal_[^/]+)$#', $path, $m)) { unset($M['events'][$m[1]]); return [200, ['success' => true]]; }
    if ($method === 'POST' && $path === $g . '/posts') { $id = 'not_' . count($M['posts']); $M['posts'][$id] = $body; return [200, ['id' => $id]]; }
    return [404, ['error' => ['message' => 'unknown ' . $method . ' ' . $path]]];
};
$GLOBALS['__vg_items'] = [];   // keine echten Quellen (GitHub/Archiv) im Test
$calls = function (string $method, string $pathPart) use (&$M) { return count(array_filter($M['calls'], fn($c) => $c[0] === $method && strpos($c[1], $pathPart) !== false)); };

// ---------------------------------------------------------------- Konten
$PW = 'Test-Passwort-123!';
$sfx = bin2hex(random_bytes(2));
$mkrole = function (array $perms, int $sys = 0) use ($db, $sfx) { $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, ?)')->execute(['VG' . $sfx . bin2hex(random_bytes(2)), $sys]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = auth_create('own' . $sfx, $PW, 1, 'Besitzerin');
$adm2 = auth_create('adm' . $sfx, $PW, $mkrole([], 1), 'Admin 2');
$mod = auth_create('mod' . $sfx, $PW, $mkrole(['admin.access', 'vrcgroup.moderate']), 'Mod');
$banr = auth_create('bnr' . $sfx, $PW, $mkrole(['admin.access', 'vrcgroup.ban']), 'Banner');
$O = user_load($owner); $A2 = user_load($adm2); $MO = user_load($mod); $BN = user_load($banr);
t(vg_is_owner($O) && !vg_is_owner($A2), 'Besitzerin = erstes Admin-Konto; zweiter Admin ist nicht Besitzerin');
$secret = totp_new_secret(); totp_enable($owner, $secret); $O = user_load($owner);

// ---------------------------------------------------------------- Aufbau
vg_schema();
$tabs = db_tables($db);
t(!array_diff(['vrcg_account', 'vrcg_kv', 'vrcg_requests', 'vrcg_events', 'vrcg_posts'], $tabs), 'Eigene Tabellen angelegt (' . $engine . ')');
vg_schema();   // idempotent
t(isset(PERMISSIONS['vrcgroup.moderate'], PERMISSIONS['vrcgroup.ban'], TASKS['vrcgruppe']) && task_conf('vrcgruppe')['every'] === 5, 'Rechte vrcgroup.moderate/ban, Aufgabe „vrcgruppe“ alle 5 min');
$navg = admin_nav_groups(VG_ADMIN_TABS + ['nx_accounts' => ['', '', null]]);
t(in_array('vrcgruppe', $navg['nexus'][2] ?? [], true) && in_array('vrcg_mod', $navg['nexus'][2] ?? [], true), 'Menü: unter „Nexus & Apps“');
$adm = (string)file_get_contents($root . '/admin.php');
t(strpos($adm, 'VG_ADMIN_ACTIONS') !== false && strpos($adm, 'admin_vg_view($me)') !== false && strpos($adm, 'VG_ADMIN_TABS') !== false, 'admin.php: Bereiche + Aktionen eingebunden');
t(strpos((string)file_get_contents($root . '/adminapi.php'), 'vg_') === false, 'Admin-App-Schnittstelle kennt keine Gruppenkonto-Aktion');
t(vg_pause_reason() !== null && strpos(vg_task(), 'pausiert') === 0 && count($M['calls']) === 0, 'Ohne Einrichtung: pausiert, kein Aufruf');

// ---------------------------------------------------------------- Nur Besitzerin + Step-up
t($throws(fn() => vg_login($A2, 'grp', $PW_VRC), 'Nur die Besitzerin'), 'Admin darf das Gruppenkonto nicht anmelden');
t($throws(fn() => vg_login($O, 'grp', $PW_VRC), 'ohne zweiten Faktor'), 'Besitzerin ohne 2FA-Anmeldung: abgelehnt');
t(count($M['calls']) === 0, '… und dabei kein Aufruf an VRChat');
t($throws(fn() => sv_stepup($O)) && !sv_stepup_ok($O), 'ohne 2FA-Anmeldung hilft auch keine „Bestätigung“ (2026-12-19: keine erneute Abfrage)');
$GLOBALS['__log_admin_ctx'] = true;
t($throws(fn() => vg_login($O, 'grp', $PW_VRC), 'nie über Admin-App'), 'Über die Admin-App: nie');
unset($GLOBALS['__log_admin_ctx']);
$Op = $O + ['preview' => 1];
t($throws(fn() => vg_login($Op, 'grp', $PW_VRC), 'Ansicht als Rolle'), 'In „Ansicht als Rolle“: nie');
test_2fa_session((int)$owner);
t(sv_stepup_ok($O) && !sv_stepup_ok($A2), '2FA-Anmeldung der Besitzerin genügt (gilt nur für ihre Sitzung)');

// ---------------------------------------------------------------- Anmelden (2FA), Passwort nie gespeichert, Cookie verschlüsselt
t($throws(fn() => vg_login($O, 'grp', 'falsch'), 'Passwort falsch'), 'Falsches VRChat-Passwort → Fehler');
$r = vg_login($O, 'grp', $PW_VRC);
t(($r['need2fa'] ?? []) === ['totp', 'otp'] && isset($_SESSION['vg_pending']) && strpos(serialize($_SESSION), $AUTHC) === false, '2FA verlangt; Zwischenstand in der Sitzung nur verschlüsselt');
t($throws(fn() => vg_login_2fa($O, 'totp', '000000'), 'Code stimmt nicht'), 'Falscher 2FA-Code → Fehler');
t($throws(fn() => vg_login_2fa($A2, 'totp', '123456'), 'Nur die Besitzerin'), 'Admin kann den 2FA-Schritt nicht abschließen');
$r = vg_login_2fa($O, 'totp', '123456');
$acc = vg_account();
t($acc && $acc['vrc_id'] === $GACC && ($acc['jar']['auth'] ?? '') === $AUTHC && !isset($_SESSION['vg_pending']), 'Angemeldet; Cookie entschlüsselbar, Zwischenstand gelöscht');
$raw = (string)$db->query('SELECT cookies FROM vrcg_account WHERE id = 1')->fetchColumn();
t(strpos($raw, 'gcm:') === 0 && strpos($raw, $AUTHC) === false, 'Cookie in der Datenbank verschlüsselt (AES-256-GCM)');
$scan = function (string $needle) use ($db, $tmp): array {
    $hits = [];
    if (db_is_mysql()) {   // alle Tabellen dieser Installation (alle Module + JSON-Dokumente), roh über das Präfix
        $d = site_db(); $st = $d->rawPrepare('SHOW TABLES LIKE ?'); $st->execute([str_replace('_', '\\_', $d->globalPrefix) . '%']);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $tb) foreach ($d->rawQuery('SELECT * FROM `' . $tb . '`')->fetchAll(PDO::FETCH_ASSOC) as $row)
            if (strpos(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $needle) !== false) $hits[] = $tb;
    } else foreach ([site_db(), vrc_db(), cal_db()] as $d) foreach (db_tables($d) as $tb) {
        foreach ($d->query('SELECT * FROM "' . $tb . '"')->fetchAll(PDO::FETCH_ASSOC) as $row) if (strpos(json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $needle) !== false) $hits[] = $tb;
    }
    // Dateien (SQLite inkl. -wal/-shm, Sitzungen, Schlüssel, Cache) roh durchsuchen – mit grep in einem EIGENEN Prozess: öffnet und schließt
    // dieser Prozess die SQLite-Datei selbst, verliert er seine POSIX-Sperren darauf (fcntl) und die Datei kann beschädigt werden
    exec('grep -rlaF -- ' . escapeshellarg($needle) . ' ' . escapeshellarg($tmp) . ' 2>/dev/null', $gl);
    foreach ($gl as $f) $hits[] = $f;
    if (strpos(serialize($_SESSION), $needle) !== false) $hits[] = 'SESSION';
    return array_unique($hits);
};
$GLOBALS['__vg_scan'] = $scan;
t((bool)array_filter($scan('GhostNode-Gruppe'), fn($x) => strpos($x, 'vrcg_account') !== false), 'Gegenprobe: die Suche findet gespeicherte Werte (Anzeigename in vrcg_account)');
t($scan($PW_VRC) === [], 'VRChat-Passwort nirgends gespeichert (alle Tabellen, alle Dateien inkl. SQLite/Sitzung, $_SESSION)');
t(($h = $scan($AUTHC)) === [] , 'Sitzungs-Cookie nirgends im Klartext' . ($h ? ' – ' . implode(', ', $h) : ''));
t((bool)$db->query("SELECT COUNT(*) FROM event_log WHERE action = 'VRChat-Gruppenkonto angemeldet'")->fetchColumn(), 'Anmeldung im Ereignis-/Audit-Log');

// Hauptkonto wird abgelehnt
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$owner, $MAIN, 'Hauptkonto', vrc_encrypt([]), time()]);
vg_login($O, 'main', $PW_VRC);
t($throws(fn() => vg_login_2fa($O, 'totp', '123456'), 'Hauptkonto') && vg_account()['vrc_id'] === $GACC, 'Eigenes verknüpftes Hauptkonto als Gruppenkonto: abgelehnt (bestehendes Gruppenkonto bleibt)');
unset($_SESSION['vg_pending']);

// ---------------------------------------------------------------- Einstellungen, Gruppe, Admin nur lesen
$conf = ['group_id' => $GID, 'enabled' => '1', 'f_requests' => '1', 'f_auto_accept' => '1', 'f_events' => '1', 'f_posts' => '1', 'every_requests' => '1', 'min_trust' => '', 'min_age_days' => '0',
         'p_src' => ['rel_vrc', 'news'], 'p_max' => '9', 'budget' => '60', 'notify_push' => '1'];
t($throws(fn() => vg_conf_save($A2, $conf), 'Nur die Besitzerin') && $throws(fn() => vg_conf_save($MO, $conf), 'Nur die Besitzerin'), 'Admins/Moderation dürfen Kriterien und Schalter nicht ändern');
$M['owner'] = $GACC;
t($throws(fn() => vg_conf_save($O, $conf), 'Besitzer dieser Gruppe'), 'Gruppenkonto als Gruppenbesitzer: abgelehnt (Gruppe bleibt beim Hauptkonto)');
$M['owner'] = $MAIN;
vg_conf_save($O, $conf);
$c = vg_conf();
t($c['group_id'] === $GID && $c['every']['requests'] === 10 && $c['posts']['max_day'] === 3 && $c['adult_group'] === false && in_array('group-calendar-manage', vg_account()['group']['perms'], true), 'Gespeichert: Mindestabstand 10 min, höchstens 3 Beiträge/Tag, jugendfrei, Rechte gemerkt');
t($throws(fn() => vg_conf_save($O, $conf + ['adult_group' => '1']), '18+'), '18+-Gruppe nur mit ausdrücklicher Bestätigung');
ob_start(); admin_vg_view($A2); $hA = ob_get_clean();
ob_start(); admin_vg_view($O); $hO = ob_get_clean();
t(strpos($hA, 'value="vg_login"') === false && strpos($hA, 'value="vg_conf"') === false && strpos($hA, 'value="vg_logout"') === false && strpos($hA, 'Nur ansehen') !== false && strpos($hA, ' disabled') !== false,
  'Admin sieht den Stand nur lesend (keine Anmelde-/Speicher-Formulare)');
t(strpos($hO, 'value="vg_login"') !== false && strpos($hO, 'value="vg_conf"') !== false && strpos($hO, 'inoffiziell') !== false && strpos($hO, '<script') === false && strpos($hO, ' onsubmit=') === false,
  'Besitzerin (mit Step-up) sieht Anmelden + Einstellungen, Hinweis zur inoffiziellen API, kein Inline-Skript');
t(preg_match_all('/class="panel sz-(s|m|l|xl)/', $hO) >= 6 && strpos($hO, 'class="panel"') === false, 'Karten im 4er-Raster (sz-s|m|l|xl)');

// ---------------------------------------------------------------- Kriterien
$mkUser = function (string $name, string $vrc) use ($PW, $mkrole) { $id = auth_create($name . bin2hex(random_bytes(2)), $PW, $mkrole([]), $name); vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$id, $vrc, $name, vrc_encrypt([]), time()]); return $id; };
$U = fn(string $x) => 'usr_' . str_repeat($x, 8) . '-0000-4000-8000-' . str_repeat($x, 12);
$OK = $U('1'); $UNL = $U('2'); $BAN = $U('3'); $WARN = $U('4'); $NEW = $U('5'); $TRL = $U('6'); $OFF = $U('7');
$uOK = $mkUser('klar', $OK); $mkUser('bann', $BAN); $mkUser('warn', $WARN); $mkUser('neu', $NEW); $mkUser('troll', $TRL); $uOFF = $mkUser('aus', $OFF);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$uOFF]);
$db->prepare("INSERT INTO bans (label, state, created) VALUES ('t', 'active', ?)")->execute([time()]); $bid = (int)$db->lastInsertId();
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'vrc', ?, ?)")->execute([$bid, $BAN, time()]);
vrc_db()->prepare("INSERT INTO warn_reports (target, reporter, reason, created, updated, expires) VALUES (?, 'usr_x', 'troll', ?, ?, ?)")->execute([$WARN, time(), time(), time() + 86400]);
$prof = fn(array $tags, string $joined) => ['tags' => $tags, 'date_joined' => $joined];
$old = date('Y-m-d', time() - 400 * 86400);
$cc = vg_conf();
t(vg_evaluate($OK, null, $cc)['verdict'] === 'accept', 'Verknüpft, aktiv, sauber → eindeutig (annehmen)');
t(vg_evaluate($UNL, null, $cc)['verdict'] === 'manual', 'Nicht verknüpft → von Hand');
t(vg_evaluate($OFF, null, $cc)['verdict'] === 'manual', 'GhostID deaktiviert → von Hand');
t(vg_evaluate($BAN, null, $cc)['verdict'] === 'manual' && in_array('Auf der GhostNode-Bannliste.', vg_evaluate($BAN, null, $cc)['reasons'], true), 'Auf der Bannliste → von Hand');
t(vg_evaluate($WARN, null, $cc)['verdict'] === 'manual', 'Auf der Warnliste → von Hand');
$cc['criteria'] = ['min_trust' => 'known', 'min_age_days' => 90];
t(vg_evaluate($OK, null, $cc)['verdict'] === 'manual', 'Profil nötig, aber nicht abgerufen → von Hand');
t(vg_evaluate($OK, $prof(['system_trust_basic', 'system_trust_known'], $old), $cc)['verdict'] === 'accept', 'Vertrauensstufe + Kontoalter erfüllt → annehmen');
t(vg_evaluate($OK, $prof(['system_trust_basic'], $old), $cc)['verdict'] === 'manual', 'Vertrauensstufe zu niedrig → von Hand');
t(vg_evaluate($NEW, $prof(['system_trust_basic', 'system_trust_known'], date('Y-m-d', time() - 10 * 86400)), $cc)['verdict'] === 'manual', 'Konto zu jung → von Hand');
t(vg_evaluate($TRL, $prof(['system_trust_known', 'system_troll'], $old), $cc)['verdict'] === 'manual', 'Störer-Markierung → von Hand');
$all = []; foreach ([$OK, $UNL, $BAN, $WARN, $NEW, $TRL, $OFF, 'kaputt'] as $v) $all[] = vg_evaluate($v, null, vg_conf())['verdict'];
t(!array_diff($all, ['accept', 'manual']), 'Bewertung kennt nur „annehmen“ und „von Hand“ – nie „ablehnen“');
t(strpos((string)file_get_contents($root . '/inc/modules/vrcgruppe.php'), "'reject'") !== false && !preg_match("/vg_run_requests.*?'action' => 'reject'/s", (string)file_get_contents($root . '/inc/modules/vrcgruppe.php')), 'Hintergrundlauf schickt nie „reject“');

// 18+ nur bei ausdrücklicher 18+-Gruppe
$cc = vg_conf();
t(vg_evaluate($OK, null, $cc)['verdict'] === 'accept' && !preg_grep('/18/', vg_evaluate($OK, null, $cc)['reasons']), 'Jugendfreie Gruppe: 18+ spielt keine Rolle');
$cc['adult_group'] = true;
t(vg_evaluate($OK, null, $cc)['verdict'] === 'manual' && preg_grep('/Verified 18\+/', vg_evaluate($OK, null, $cc)['reasons']), '18+-Gruppe: ohne „Verified 18+“ nie automatisch');
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, age_status, age_until, age_src) VALUES (?, 'klar', ?, 'verified', ?, 'web')")->execute([$OK, time(), time() + 86400 * 30]);
t(vg_evaluate($OK, null, $cc)['verdict'] === 'accept', '18+-Gruppe: mit „Verified 18+“ → annehmen');
set_setting('discord_nsfw_off', '1');
t(vg_evaluate($OK, null, $cc)['verdict'] === 'manual', '18+-Gruppe bei Not-Aus: nie automatisch');
set_setting('discord_nsfw_off', '');

// ---------------------------------------------------------------- Lauf: Anfragen
$ma = fn(?array $u, string $a, string $t) => vg_mod_action($u, $a, $t, vg_mod_token($u, $a, $t));   // Aktion mit frischem Einmal-Schlüssel (wie der Knopf)
$req = fn(string $id, string $name) => ['userId' => $id, 'user' => ['id' => $id, 'displayName' => $name], 'createdAt' => '2026-12-08T10:00:00Z', 'membershipStatus' => 'requested'];
$M['requests'] = [$OK => $req($OK, 'Klar'), $UNL => $req($UNL, 'Fremd'), $BAN => $req($BAN, 'Gebannt')];
$M['calls'] = [];
$res = vg_task();
$st = fn(string $v) => (string)$db->query("SELECT state FROM vrcg_requests WHERE vrc_user = '" . $v . "'")->fetchColumn();
t($st($OK) === 'accepted' && $st($UNL) === 'pending' && $st($BAN) === 'pending' && $calls('PUT', '/requests/') === 1, 'Nur der eindeutige Treffer wird angenommen; Rest bleibt offen (' . $res . ')');
t(count(array_filter($M['calls'], fn($c) => ($c[2]['action'] ?? '') === 'reject')) === 0, 'Kein automatisches Ablehnen');
$M['calls'] = [];
vg_task();
t($calls('GET', '/requests') === 0, 'Mindestabstand: zweiter Lauf direkt danach fragt nicht erneut');
// Wiederholte Anfrage: früher entschieden, steht wieder in der Liste → wieder offen
$db->prepare("UPDATE vrcg_requests SET state = 'rejected', decided_by = 'mod', decided_at = ? WHERE vrc_user = ?")->execute([time() - 3600, $BAN]);
vg_state_set(['run_requests' => 0]); vg_task();
t($st($BAN) === 'pending' && (string)$db->query("SELECT decided_by FROM vrcg_requests WHERE vrc_user = '" . $BAN . "'")->fetchColumn() === '', 'Erneute Anfrage nach früherer Entscheidung erscheint wieder als offen');

// M3: Profil-Abrufe je Lauf begrenzt, Profil 24 h gemerkt
$cM3 = vg_conf(); $cM3['criteria']['min_trust'] = 'known'; set_setting('vrcgruppe_conf', json_encode($cM3));
$many = []; for ($i = 0; $i < 8; $i++) { $v = sprintf('usr_%08x-0000-4000-8000-%012x', 0xabc00 + $i, $i); $many[] = $v; $M['requests'][$v] = $req($v, 'Viele' . $i); }
vg_state_set(['run_requests' => 0]); $M['calls'] = []; $rr = vg_task();
$g1 = $calls('GET', '/users/');
vg_state_set(['run_requests' => 0]); $M['calls'] = []; vg_task();
$g2 = $calls('GET', '/users/');
vg_state_set(['run_requests' => 0]); $M['calls'] = []; vg_task();
$g3 = $calls('GET', '/users/');
t($g1 === VG_PROFILE_RUN && $g2 <= VG_PROFILE_RUN && $g1 + $g2 >= 10 && $g3 === 0, 'Höchstens ' . VG_PROFILE_RUN . ' Profil-Abrufe je Lauf, danach aus dem 24-h-Speicher (' . $g1 . '/' . $g2 . '/' . $g3 . ')');
t(strpos($rr, 'ungeprüft') !== false, 'Nicht abgerufene Profile bleiben „noch ungeprüft“ (kein Annehmen)');
foreach ($many as $v) unset($M['requests'][$v]);
$cM3['criteria']['min_trust'] = ''; set_setting('vrcgruppe_conf', json_encode($cM3));

// ---------------------------------------------------------------- Budget (atomar, Rücklage für Moderation von Hand)
$cB = vg_conf(); $cB['budget'] = 15; set_setting('vrcgruppe_conf', json_encode($cB));
$b = vg_budget();
t($b['auto'] === 10 && $b['reserve'] === 5, 'Budget 15/Std.: 10 automatisch, 5 Rücklage für die Moderation');
$db->prepare('DELETE FROM vrcg_budget')->execute();
$taken = 0; for ($i = 0; $i < 25; $i++) { try { vg_budget_take(); $taken++; } catch (VgBackoff $e) { } }
t($taken === 10 && vg_budget()['used'] === 10, 'Zähler stoppt genau an der Grenze (atomares UPDATE … WHERE used < Grenze)');
vg_state_set(['run_requests' => 0]); $M['calls'] = [];
$rb = vg_task();
t(count($M['calls']) === 0 && strpos($rb, 'Budget') !== false, 'Automatische Läufe stoppen, wenn ihr Anteil verbraucht ist');
t(strpos($ma($O, 'reject', $UNL), 'Erledigt') === 0 && count($M['calls']) === 1 && vg_budget()['manual'] === 1, 'Moderation von Hand geht trotzdem (nur 429 bremst sie)');
$db->prepare("UPDATE vrcg_requests SET state = 'pending' WHERE vrc_user = ?")->execute([$UNL]);
$db->prepare('DELETE FROM vrcg_budget')->execute();
$cB['budget'] = 60; set_setting('vrcgruppe_conf', json_encode($cB));
vg_state_set(['probe_a' => 1]); vg_state_set(['probe_b' => 2]);
t(vg_state()['probe_a'] === 1 && vg_state()['probe_b'] === 2 && vg_kv('st:probe_a') === '1' && vg_kv('state', '-') === '-', 'Zustand je Feld in eigener Zeile (gleichzeitige Schreiber überschreiben sich nicht)');

// ---------------------------------------------------------------- Pause bei Not-Aus und Wartung
foreach ([['discord_nsfw_off', '1', 'Not-Aus'], ['maintenance', '1', 'Wartung']] as [$k, $v, $label]) {
    set_setting($k, $v); vg_state_set(['run_requests' => 0, 'run_events' => 0, 'run_posts' => 0]); $M['calls'] = [];
    $r1 = vg_task();
    t(strpos($r1, 'pausiert') === 0 && count($M['calls']) === 0 && $throws(fn() => $ma($O, 'kick', $UNL), 'pausiert'), $label . ': Hintergrund und Moderation pausieren, kein Aufruf');
    set_setting($k, $k === 'maintenance' ? '0' : '');
}

// ---------------------------------------------------------------- Events (idempotent, Freigabe-Text, Zeiten, Absagen, Aufräumen)
$cid = cal_insert(['title' => 'Community-Abend', 'description' => 'Wir treffen uns', 'location' => 'GhostNode Hub', 'url' => '', 'start_at' => date('Y-m-d H:i', time() + 86400), 'end_at' => date('Y-m-d H:i', time() + 90000), 'all_day' => 0, 'private' => 0]);
$pid = cal_insert(['title' => 'Privat', 'description' => '', 'location' => '', 'url' => '', 'start_at' => date('Y-m-d H:i', time() + 86400), 'end_at' => date('Y-m-d H:i', time() + 90000), 'all_day' => 0, 'private' => 1]);
$nid = cal_insert(['title' => 'NSFW Party', 'description' => '', 'location' => '', 'url' => '', 'start_at' => date('Y-m-d H:i', time() + 86400), 'end_at' => date('Y-m-d H:i', time() + 90000), 'all_day' => 0, 'private' => 0]);
cl_db()->prepare("INSERT INTO clubs (slug, name, owner, created, listed, adult) VALUES (?, 'Tanzclub', ?, ?, 1, 0)")->execute(['tanz' . $sfx, $OK, time()]); $clubId = (int)cl_db()->lastInsertId();
cl_db()->prepare("INSERT INTO clubs (slug, name, owner, created, listed, adult) VALUES (?, 'Nachtclub', ?, ?, 1, 1)")->execute(['nacht' . $sfx, $OK, time()]); $adultClub = (int)cl_db()->lastInsertId();
cl_db()->prepare("INSERT INTO club_events (club_id, title, descr, starts, ends, created_by, created) VALUES (?, 'Tanzabend', 'Musik', ?, ?, ?, ?)")->execute([$clubId, time() + 7200, time() + 14400, $OK, time()]); $ceid = (int)cl_db()->lastInsertId();
cl_db()->prepare("INSERT INTO club_events (club_id, title, descr, starts, ends, created_by, created) VALUES (?, 'Geheim', '', ?, ?, ?, ?)")->execute([$adultClub, time() + 7200, time() + 14400, $OK, time()]); $aeid = (int)cl_db()->lastInsertId();
$cand = array_map(fn($x) => $x['src'] . $x['id'], vg_event_candidates());
t(in_array('cal' . $cid, $cand, true) && in_array('club' . $ceid, $cand, true) && !in_array('cal' . $pid, $cand, true) && !in_array('cal' . $nid, $cand, true) && !in_array('club' . $aeid, $cand, true),
  'Kandidaten: nur öffentlich + jugendfrei (privat, NSFW-Titel, 18+-Club fehlen)');
t($throws(fn() => vg_event_optin($O, 'cal', $pid, true), 'privat') && $throws(fn() => vg_event_optin($O, 'club', $aeid, true), '18+') && $throws(fn() => vg_event_optin($O, 'cal', $nid, true), '18+'), 'Freigabe von privat/18+ abgelehnt');
t($throws(fn() => vg_event_optin($A2, 'cal', $cid, true), 'Nur die Besitzerin'), 'Event-Freigabe nur durch die Besitzerin');
t((int)$db->query('SELECT COUNT(*) FROM vrcg_events')->fetchColumn() === 0, 'Standard: kein Event freigegeben (opt-in)');
vg_event_optin($O, 'cal', $cid, true); vg_event_optin($O, 'club', $ceid, true);
$evrow = fn(string $src, int $id) => vg_db()->query("SELECT * FROM vrcg_events WHERE src = '" . $src . "' AND src_id = " . $id)->fetch(PDO::FETCH_ASSOC);
t(strlen((string)$evrow('cal', $cid)['approved_hash']) === 40 && strpos((string)$evrow('cal', $cid)['approved'], 'Community-Abend') !== false, 'Freigabe merkt den freigegebenen Text (Prüfsumme)');
$w = 0; $M['calls'] = [];
$r1 = vg_run_events($w);
t(count($M['events']) === 2 && $calls('POST', '/calendar/') === 2, 'Zwei Events angelegt (' . $r1 . ')');
$ev = array_values($M['events']);
t($ev[0]['accessType'] === 'group' && $ev[0]['isDraft'] === false && $ev[0]['sendCreationNotification'] === false && in_array($ev[1]['category'], ['other', 'dance'], true) && preg_match('/Z$/', $ev[0]['startsAt']), 'Event-Inhalt: nur Gruppe, kein Entwurf, keine Massenbenachrichtigung, UTC-Zeit');
$w = 0; $M['calls'] = []; vg_run_events($w);
t(count($M['calls']) === 0 && count($M['events']) === 2, 'Zweiter Abgleich ohne Änderung: kein Aufruf (idempotent)');
$calCid = (string)$evrow('cal', $cid)['vrc_event_id'];
cal_update($cid, ['title' => 'Community-Abend (neu)']);
$w = 0; $M['calls'] = []; vg_run_events($w);
t(count($M['calls']) === 0 && $M['events'][$calCid]['title'] === 'Community-Abend' && $evrow('cal', $cid)['state'] === 'review', 'Textänderung nach Freigabe → kein PUT, Zustand „neu prüfen“, alter Text bleibt');
ob_start(); admin_vg_view($O); $hR = ob_get_clean();
t(strpos($hR, 'Neu freigeben') !== false && strpos($hR, 'bitte neu freigeben') !== false, 'Zentrale zeigt „Neu freigeben“');
cal_update($cid, ['start_at' => date('Y-m-d H:i', time() + 2 * 86400), 'end_at' => date('Y-m-d H:i', time() + 2 * 86400 + 3600)]);
$w = 0; $M['calls'] = []; vg_run_events($w);
t($calls('PUT', '/event') === 1 && $M['events'][$calCid]['title'] === 'Community-Abend' && $M['events'][$calCid]['startsAt'] === gmdate('Y-m-d\TH:i:s\Z', strtotime(date('Y-m-d H:i', time() + 2 * 86400))), 'Zeitänderung wird trotzdem gespiegelt – mit dem freigegebenen Text');
vg_event_optin($O, 'cal', $cid, true);
$w = 0; $M['calls'] = []; vg_run_events($w);
t($calls('PUT', '/event') === 1 && $M['events'][$calCid]['title'] === 'Community-Abend (neu)' && $evrow('cal', $cid)['state'] === 'synced' && count($M['events']) === 2, 'Neu freigegeben → neuer Text per PUT (kein Doppel-Event)');
cl_db()->prepare("UPDATE club_events SET descr = 'jetzt mit NSFW-Bereich' WHERE id = ?")->execute([$ceid]);
$w = 0; $M['calls'] = []; vg_run_events($w);
t($calls('DELETE', '/calendar/') === 1 && count($M['events']) === 1 && $calls('PUT', '/event') === 0, 'Neuer Text fällt durch den 18+-Filter → Event wird gelöscht');
// Absage während Not-Aus: nur Löschen läuft trotzdem
set_setting('discord_nsfw_off', '1');
cal_db()->prepare('UPDATE events SET cancelled = 1 WHERE id = ?')->execute([$cid]);
$M['calls'] = []; $rp = vg_task();
t(strpos($rp, 'pausiert') === 0 && $calls('DELETE', '/calendar/') === 1 && count($M['events']) === 0 && count($M['calls']) === 1, 'Not-Aus: nur das Löschen (Absage) läuft, sonst nichts');
set_setting('discord_nsfw_off', '');
$M['calls'] = []; vg_task();
t($calls('DELETE', '/calendar/') === 0, 'Danach nichts mehr zu löschen');
// Funktion „Events“ aus → alle übertragenen Events weg
$cid2 = cal_insert(['title' => 'Spieleabend', 'description' => 'Brettspiele', 'location' => '', 'url' => '', 'start_at' => date('Y-m-d H:i', time() + 86400), 'end_at' => date('Y-m-d H:i', time() + 90000), 'all_day' => 0, 'private' => 0]);
vg_event_optin($O, 'cal', $cid2, true);
vg_state_set(['run_events' => 0]); $M['calls'] = []; vg_task();
t(count($M['events']) === 1, 'Neues freigegebenes Event angelegt');
$cE = vg_conf(); $cE['features']['events'] = false; set_setting('vrcgruppe_conf', json_encode($cE));
$M['calls'] = []; vg_task();
t(count($M['events']) === 0 && $calls('DELETE', '/calendar/') === 1 && $evrow('cal', $cid2)['state'] === 'deleted', 'Funktion „Events“ ausgeschaltet → übertragene Events werden gelöscht');
$cE['features']['events'] = true; set_setting('vrcgruppe_conf', json_encode($cE));
vg_event_optin($O, 'cal', $cid2, false);
cl_db()->prepare("UPDATE club_events SET descr = 'Musik' WHERE id = ?")->execute([$ceid]);
cl_db()->prepare('UPDATE clubs SET adult = 1 WHERE id = ?')->execute([$clubId]);
vg_db()->prepare("UPDATE vrcg_events SET optin = 1 WHERE src = 'club'")->execute();
$w = 0; $M['calls'] = []; vg_run_events($w);
t(count($M['events']) === 0 && $calls('POST', '/calendar/') === 0, 'Club wird 18+ → nie (mehr) in die Gruppe');

// ---------------------------------------------------------------- Ankündigungen
$GLOBALS['__vg_items'] = [['src' => 'rel_vrc', 'ref' => '9.0.0', 'title' => 'VRC Nexus 9.0.0 ist da', 'body' => 'Alt']];
$w = 0; $M['calls'] = []; vg_run_posts($w);
t(count($M['posts']) === 0 && (string)$db->query("SELECT state FROM vrcg_posts WHERE ref = '9.0.0'")->fetchColumn() === 'seen', 'Erster Lauf einer Quelle: vorhandene Einträge nur gemerkt, nichts gepostet');
$GLOBALS['__vg_items'][] = ['src' => 'rel_vrc', 'ref' => '9.1.0', 'title' => 'VRC Nexus 9.1.0 ist da', 'body' => 'Neu'];
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note1', 'title' => 'Neuigkeit', 'body' => 'Text'];
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note2', 'title' => 'Update', 'body' => 'Mehr', 'raw' => "- 🔞 geheim"];
$GLOBALS['__vg_items'][] = ['src' => 'rel_bot', 'ref' => '3.0.0', 'title' => 'Bot', 'body' => 'nicht eingeschaltet'];
$w = 0; vg_run_posts($w);   // news: erster Lauf = Basis
t(count($M['posts']) === 1 && array_values($M['posts'])[0]['title'] === 'VRC Nexus 9.1.0 ist da' && array_values($M['posts'])[0]['visibility'] === 'group' && array_values($M['posts'])[0]['sendNotification'] === false, 'Neue Version → ein Gruppen-Beitrag (nur Gruppe, ohne Massenbenachrichtigung)');
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note3', 'title' => 'Neues Feature', 'body' => 'Text'];
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note4', 'title' => 'NSFW-Bereich neu', 'body' => 'x'];
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note5', 'title' => 'Hinweis', 'body' => 'Siehe 🔞 ***'];
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note6', 'title' => 'Wartung', 'body' => 'Morgen'];
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note7', 'title' => 'Event', 'body' => 'Bald'];
$c2 = vg_conf(); $c2['posts']['max_day'] = 2; set_setting('vrcgruppe_conf', json_encode($c2));
for ($i = 0; $i < 5; $i++) { $w = 0; vg_run_posts($w); }
$sk = $db->query("SELECT ref FROM vrcg_posts WHERE state = 'skipped' ORDER BY ref")->fetchAll(PDO::FETCH_COLUMN);
t(count($M['posts']) === 2 && vg_posts_sent_24h() === 2, 'Grenze: höchstens 2 Beiträge je 24 Std. (eingestellt), Rest wartet');
t($sk === ['note4', 'note5'] && !array_filter($M['posts'], fn($p) => vg_is_nsfw($p['title'] . ' ' . $p['text'])), '18+-Einträge werden übersprungen, nie gepostet');
t((int)$db->query("SELECT COUNT(*) FROM vrcg_posts WHERE src = 'rel_bot'")->fetchColumn() === 0, 'Nicht eingeschaltete Quelle bleibt unberührt');
// L2: kurz vor dem Senden neu prüfen – zurückgezogener Eintrag und nachträglich 18+ gewordener Text gehen nie raus
$GLOBALS['__vg_items'] = array_values(array_filter($GLOBALS['__vg_items'], fn($x) => $x['ref'] !== 'note6'));
foreach ($GLOBALS['__vg_items'] as &$x) if ($x['ref'] === 'note7') $x['body'] = 'Bald 🔞 ***'; unset($x);
$GLOBALS['__vg_now'] = time() + 86400 + 60;
for ($i = 0; $i < 3; $i++) { $w = 0; vg_run_posts($w); }
$pst = fn(string $ref) => (string)$db->query("SELECT state FROM vrcg_posts WHERE ref = '" . $ref . "'")->fetchColumn();
t($pst('note6') === 'gone' && $pst('note7') === 'skipped' && count($M['posts']) === 2, 'Vor dem Senden neu geprüft: zurückgezogen → nicht gesendet, jetzt 18+ → übersprungen');
set_setting('discord_nsfw_off', '1');
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note8', 'title' => 'Treffen', 'body' => 'Abends'];
$w = 0; $before = count($M['posts']); vg_run_posts($w);
t(count($M['posts']) === $before && $pst('note8') === 'queued', 'Bei Not-Aus: kein Beitrag (Eintrag wartet)');
set_setting('discord_nsfw_off', '');
// L9: Zeitüberschreitung → „sending“, zählt zur Grenze, nie doppelt; Fehlercode → zurück in die Warteschlange
$GLOBALS['__vg_now'] = time() + 3 * 86400;
$M['mode'] = 'timeout';
$w = 0; $thr = $throws(fn() => vg_run_posts($w), 'nicht erreichbar');
t($thr && $pst('note8') === 'sending' && vg_posts_sent_24h() === 1, 'Zeitüberschreitung: Beitrag bleibt „sending“ und zählt zur Tagesgrenze');
$M['mode'] = '';
$before = count($M['posts']); for ($i = 0; $i < 3; $i++) { $w = 0; vg_run_posts($w); }
t($pst('note8') === 'sending' && count($M['posts']) === $before, '… und wird nie automatisch erneut gesendet (keine Doppel-Beiträge)');
$GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'note9', 'title' => 'Info', 'body' => 'Kurz'];
$GLOBALS['__vg_now'] = time() + 5 * 86400; $w = 0; vg_run_posts($w);   // note9 einreihen (+ ggf. senden)
$db->prepare("UPDATE vrcg_posts SET state = 'queued', sent_at = 0, attempts = 0 WHERE ref = 'note9'")->execute();
$GLOBALS['__vg_now'] = time() + 7 * 86400;
$M['mode'] = 'postfail';
for ($i = 0; $i < 3; $i++) { $w = 0; try { vg_run_posts($w); } catch (VgError $e) { } }
$r9 = $db->query("SELECT state, attempts FROM vrcg_posts WHERE ref = 'note9'")->fetch(PDO::FETCH_ASSOC);
t($r9['state'] === 'error' && (int)$r9['attempts'] === 3, 'Abgelehnt von VRChat: zurück in die Warteschlange, nach 3 Versuchen aufgegeben');
$M['mode'] = '';
unset($GLOBALS['__vg_now']);
$c2['posts']['max_day'] = 99; set_setting('vrcgruppe_conf', json_encode($c2));
for ($k = 0; $k < 6; $k++) $GLOBALS['__vg_items'][] = ['src' => 'news', 'ref' => 'neu' . $k, 'title' => 'Neu ' . $k, 'body' => 'x'];
$beforeP = count($M['posts']); $GLOBALS['__vg_now'] = time() + 10 * 86400;
for ($i = 0; $i < 6; $i++) { $w = 0; vg_run_posts($w); }
t(count($M['posts']) - $beforeP <= VG_POST_MAX_DAY && count($M['posts']) > $beforeP, 'Auch bei manipulierter Einstellung höchstens ' . VG_POST_MAX_DAY . ' Beiträge je 24 Std.');
unset($GLOBALS['__vg_now']); $GLOBALS['__vg_items'] = [];
vg_conf_save($O, $conf);

// ---------------------------------------------------------------- Moderation von Hand
$M['calls'] = [];
t($throws(fn() => $ma($MO, 'ban', $UNL), 'vrcgroup.ban'), 'Moderation ohne Ban-Recht darf nicht bannen');
t($throws(fn() => $ma($BN, 'kick', $UNL), 'vrcgroup.moderate'), 'Ban-Recht allein darf nicht entfernen');
t($throws(fn() => vg_mod_action($MO, 'reject', $UNL, ''), 'Knopf') && $throws(fn() => vg_mod_action($MO, 'reject', $UNL, str_repeat('a', 32)), 'Knopf'), 'Ohne gültigen Einmal-Schlüssel: nichts (confirm=1 reicht nicht)');
$tk = vg_mod_token($MO, 'reject', $BAN);
t($throws(fn() => vg_mod_action($MO, 'reject', $UNL, $tk), 'Knopf') && $throws(fn() => vg_mod_action($MO, 'reject', $BAN, $tk), 'Knopf'), 'Schlüssel gilt nur für Aktion + Ziel und nur einmal');
t($throws(fn() => vg_mod_action($BN, 'reject', $BAN, vg_mod_token($MO, 'reject', $BAN)), 'vrcgroup.moderate'), 'Schlüssel einer anderen Person hilft nicht');
$TEAM = $U('8'); vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$mod, $TEAM, 'Mod', vrc_encrypt([]), time()]);
t($throws(fn() => $ma($O, 'ban', $MAIN), 'geschützt') && $throws(fn() => $ma($BN, 'ban', $GACC), 'Gruppenkonto') && $throws(fn() => $ma($O, 'ban', $TEAM), 'Teammitglied'), 'Geschützt: Hauptkonto der Besitzerin, Gruppenkonto, Team mit vrcgroup.*-Rechten');
t($throws(fn() => $ma($MO, 'kick', $UNL), 'Mitgliederliste'), 'Entfernen nur für Personen aus der geladenen Mitgliederliste');
t($throws(fn() => $ma($BN, 'ban', $NEW), 'Mitglieder oder Anfragende'), 'Bannen (nicht Besitzerin) nur für Mitglieder/Anfragende');
t(count($M['calls']) === 0, '… und dabei kein Aufruf');
t(strpos($ma($MO, 'reject', $UNL), 'Erledigt') === 0 && $st($UNL) === 'rejected', 'Ablehnen von Hand (Moderation) geht');
$M['members'] = [['userId' => $OK, 'user' => ['displayName' => 'Klar'], 'joinedAt' => '2026-11-01T00:00:00Z'], ['userId' => $UNL, 'user' => ['displayName' => 'Fremd'], 'joinedAt' => '2026-11-02T00:00:00Z']];
t(strpos(vg_mod_refresh($MO), '2 Mitglieder') === 0 && count(vg_mod_cache()['audit']) === 1, 'Listen + Gruppen-Protokoll laden (zwischengespeichert)');
$ma($MO, 'kick', $UNL); $ma($BN, 'ban', $UNL); $ma($BN, 'unban', $UNL); $ma($O, 'ban', $NEW);
t($calls('DELETE', '/members/') === 1 && $calls('POST', '/bans') === 2 && $calls('DELETE', '/bans/') === 1, 'Entfernen, bannen, entbannen über das Gruppenkonto (Besitzerin darf jeden bannen)');
$aud = $db->prepare("SELECT COUNT(*) FROM admin_audit WHERE action LIKE 'VRChat-Gruppe: %' AND actor = ?");
$aud->execute([$MO['username']]); $am = (int)$aud->fetchColumn(); $aud->closeCursor(); $aud->execute([$BN['username']]); $ab = (int)$aud->fetchColumn(); $aud->closeCursor();
t($am >= 2 && $ab >= 2, 'Jede Aktion im Audit-Log mit der handelnden Person');
ob_start(); admin_vg_mod_view($MO); $hm = ob_get_clean();
ob_start(); admin_vg_mod_view($BN); $hb = ob_get_clean();
t(strpos($hm, 'value="kick"') !== false && strpos($hm, 'value="ban"') === false && strpos($hb, 'value="ban"') !== false && strpos($hb, 'value="kick"') === false && strpos($hm, 'data-confirm=') !== false
  && preg_match('/name="tok" value="[0-9a-f]{32}"/', $hm) && strpos($hm, 'name="confirm"') === false, 'Knöpfe je Recht, jede Aktion mit Rückfrage und eigenem Einmal-Schlüssel');
// M1: 18+-Gruppe – Annehmen von Hand nur mit Verified 18+ (für niemanden eine Ausnahme)
$cA = vg_conf(); $cA['adult_group'] = true; set_setting('vrcgruppe_conf', json_encode($cA));
$M['requests'][$UNL] = $req($UNL, 'Fremd'); $db->prepare("UPDATE vrcg_requests SET state = 'pending' WHERE vrc_user = ?")->execute([$UNL]);
$M['calls'] = [];
t($throws(fn() => $ma($O, 'accept', $UNL), 'Verified 18+') && $throws(fn() => $ma($MO, 'accept', $UNL), 'Verified 18+') && count($M['calls']) === 0, '18+-Gruppe: Annehmen ohne „Verified 18+“ verweigert – auch für die Besitzerin');
ob_start(); admin_vg_mod_view($O); $h18 = ob_get_clean();
t(strpos($h18, 'kein „Verified 18+“') !== false && !preg_match('/value="accept"><input type="hidden" name="target" value="' . preg_quote($UNL, '/') . '"/', $h18), 'Knopf „Annehmen“ ausgeblendet, Grund angezeigt');
$db->prepare("INSERT INTO vrcg_requests (group_id, vrc_user, state) VALUES (?, ?, 'pending') ON CONFLICT(group_id, vrc_user) DO UPDATE SET state = 'pending'")->execute([$GID, $OK]);
t(strpos($ma($O, 'accept', $OK), 'Erledigt') === 0, '18+-Gruppe: mit „Verified 18+“ geht Annehmen von Hand');
set_setting('discord_nsfw_off', '1');
t(vg_accept_block($OK) !== null, '18+-Gruppe bei Not-Aus: niemand wird angenommen');
set_setting('discord_nsfw_off', '');
$cA['adult_group'] = false; set_setting('vrcgruppe_conf', json_encode($cA));
$GLOBALS['__log_admin_ctx'] = true;
t($throws(fn() => $ma($O, 'kick', $UNL), 'nie über Admin-App'), 'Moderation nie über die Admin-App');
unset($GLOBALS['__log_admin_ctx']);

// ---------------------------------------------------------------- Verschlüsselung (L6), sensible Parameter (L7), alte Sitzung abmelden (L8), Wortlaut
t($throws(function () { $GLOBALS['__vg_no_openssl'] = true; try { vg_encrypt(['auth' => 'x']); } finally { unset($GLOBALS['__vg_no_openssl']); } }, 'OpenSSL'), 'Ohne OpenSSL wird nichts gespeichert');
t(vg_decrypt('plain:' . base64_encode(json_encode(['auth' => 'x']))) === [] && vg_decrypt(crypto_encrypt('vrcgruppe', ['auth' => 'y']))['auth'] === 'y', '„plain:“ wird nie gelesen, „gcm:“ schon');
$rp1 = (new ReflectionFunction('vg_login'))->getParameters()[2]->getAttributes(); $rp2 = (new ReflectionFunction('admin_vg_post'))->getParameters()[1]->getAttributes();
t(($rp1[0] ?? null)?->getName() === 'SensitiveParameter' && ($rp2[0] ?? null)?->getName() === 'SensitiveParameter', 'Passwort-Parameter als #[\SensitiveParameter] markiert (nie in Stacktraces)');
test_2fa_off();
try { vg_need_owner($O, 'Test'); $msgS = ''; } catch (VgError $e) { $msgS = $e->getMessage(); }
t(strpos($msgS, 'mit 2FA neu anmelden') !== false && strpos($msgS, 'Server') === false, 'Allgemeiner Wortlaut (mit 2FA neu anmelden)');
test_2fa_session((int)$owner);
$M['calls'] = [];
vg_login($O, 'grp', $PW_VRC); vg_login_2fa($O, 'totp', '123456');
t($calls('PUT', '/logout') === 1 && vg_account()['status'] === 'ok', 'Neue Anmeldung meldet die alte Sitzung bei VRChat ab');
$good = (string)$db->query('SELECT cookies FROM vrcg_account WHERE id = 1')->fetchColumn();
$db->prepare('UPDATE vrcg_account SET cookies = ? WHERE id = 1')->execute(['plain:' . base64_encode(json_encode(['auth' => $AUTHC]))]);
$neA = (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = 'VRChat-Gruppenkonto: Sitzung abgelaufen'")->fetchColumn();
ob_start(); admin_vg_view($A2); ob_end_clean();
t(vg_account()['status'] === 'expired' && vg_pause_reason() !== null && (string)$db->query('SELECT status FROM vrcg_account WHERE id = 1')->fetchColumn() === 'ok'
  && (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = 'VRChat-Gruppenkonto: Sitzung abgelaufen'")->fetchColumn() === $neA, 'Unlesbares/Klartext-Cookie → pausiert; Ansehen durch Admins speichert/meldet nichts');
vg_task();
t((string)$db->query('SELECT status FROM vrcg_account WHERE id = 1')->fetchColumn() === 'expired' && (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = 'VRChat-Gruppenkonto: Sitzung abgelaufen'")->fetchColumn() === $neA + 1, '… erst der Hintergrundlauf speichert „abgelaufen“ und meldet einmal');
$db->prepare("UPDATE vrcg_account SET cookies = ?, status = 'ok' WHERE id = 1")->execute([$good]);
vg_state_set(['expired_notified' => 0]);

// ---------------------------------------------------------------- Nacharbeiten: Löschen mit Wiederholung, Profil-Speicher, Quelle nicht erreichbar
t((string)(new ReflectionFunction('vg_run_event_deletes'))->getReturnType() === 'int', 'Löschzähler ist eine echte Zahl (int)');
$cid3 = cal_insert(['title' => 'Quizabend', 'description' => 'Fragen', 'location' => '', 'url' => '', 'start_at' => date('Y-m-d H:i', time() + 86400), 'end_at' => date('Y-m-d H:i', time() + 90000), 'all_day' => 0, 'private' => 0]);
vg_event_optin($O, 'cal', $cid3, true);
$w = 0; vg_run_events($w);
t($evrow('cal', $cid3)['vrc_event_id'] !== '', 'Testevent übertragen');
vg_event_optin($O, 'cal', $cid3, false);
$M['mode'] = 'delfail'; $M['calls'] = [];
vg_task();
$r3 = $evrow('cal', $cid3);
t($calls('DELETE', '/calendar/') === 1 && (int)$r3['del_tries'] === 1 && (int)$r3['del_next'] >= time() + 290 && $r3['vrc_event_id'] !== '', 'Löschen scheitert (500, Text „Nicht gefunden“ täuscht) → nicht als gelöscht gewertet, Wartezeit');
$M['calls'] = []; vg_task();
t($calls('DELETE', '/calendar/') === 0, 'Während der Wartezeit kein neuer Versuch');
for ($i = 0; $i < 12; $i++) { $GLOBALS['__vg_now'] = (int)$evrow('cal', $cid3)['del_next'] + 1; vg_task(); }
$r3 = $evrow('cal', $cid3); $M['calls'] = []; $GLOBALS['__vg_now'] = time() + 40 * 86400; vg_task();
t((int)$r3['del_tries'] === VG_DEL_MAX && strpos((string)$r3['error'], 'aufgegeben') !== false && $calls('DELETE', '/calendar/') === 0, 'Nach ' . VG_DEL_MAX . ' Versuchen aufgegeben (Hinweis), danach keine Aufrufe mehr');
unset($GLOBALS['__vg_now']);
$db->prepare("UPDATE vrcg_events SET del_tries = 0, del_next = 0 WHERE src = 'cal' AND src_id = ?")->execute([$cid3]);
$M['mode'] = 'del404'; vg_task(); $M['mode'] = '';
t($evrow('cal', $cid3)['state'] === 'deleted' && $evrow('cal', $cid3)['vrc_event_id'] === '', 'HTTP 404 beim Löschen (am Status erkannt) → als gelöscht vermerkt');
vg_kv_set('prof:usr_alt', json_encode(['t' => time() - 2 * 86400, 'p' => null])); vg_kv_set('prof:usr_neu', json_encode(['t' => time(), 'p' => null]));
t(vg_profile_prune() >= 1 && vg_kv('prof:usr_alt', '-') === '-' && vg_kv('prof:usr_neu', '-') !== '-', 'Abgelaufene Profile werden aus dem Speicher gelöscht, frische bleiben');
$db->prepare("INSERT INTO vrcg_posts (src, ref, title, body, state, created) VALUES ('news', 'offline1', 'Offline', 'x', 'queued', ?)")->execute([time()]);
$db->prepare("UPDATE vrcg_posts SET state = 'seen' WHERE state = 'queued' AND ref <> 'offline1'")->execute();
$GLOBALS['__vg_items'] = []; $GLOBALS['__vg_now'] = time() + 30 * 86400;
$w = 0; vg_run_posts($w);
t($pst('offline1') === 'queued', 'Quelle nicht erreichbar (nichts geliefert) → Beitrag bleibt in der Warteschlange, nie „gone“');
$GLOBALS['__vg_items'] = [['src' => 'news', 'ref' => 'anders', 'title' => 'Anders', 'body' => 'x']];
$w = 0; vg_run_posts($w);
t($pst('offline1') === 'gone', 'Quelle liefert, Eintrag fehlt → „gone“');
unset($GLOBALS['__vg_now']); $GLOBALS['__vg_items'] = [];
$db->prepare("UPDATE vrcg_posts SET state = 'seen' WHERE state = 'queued'")->execute();

// ---------------------------------------------------------------- 429 → Rückzug
$M['mode'] = '429'; $M['calls'] = [];
vg_state_set(['run_requests' => 0, 'run_events' => 0, 'run_posts' => 0]);
$r429 = vg_task();
$s = vg_state();
t(count($M['calls']) === 1 && (int)$s['backoff_until'] > time() + 60 && (int)$s['backoff_n'] === 1 && strpos($r429, 'bremst') !== false, '429 → sofort aufhören, Pause mit Wartezeit (' . $r429 . ')');
$M['calls'] = [];
t(strpos(vg_task(), 'pausiert') === 0 && count($M['calls']) === 0 && strpos((string)vg_pause_reason(), 'bremst') !== false, 'Während der Pause: kein Aufruf');
$GLOBALS['__vg_now'] = (int)$s['backoff_until'] + 1; vg_state_set(['run_requests' => 0]);
$M['calls'] = []; vg_task();
$s2 = vg_state();
t((int)$s2['backoff_n'] === 2 && (int)$s2['backoff_until'] - vg_now() > (int)$s['backoff_until'] - time() + 30, 'Weiter 429 → längere Pause (wachsend)');
$M['mode'] = ''; $GLOBALS['__vg_now'] = (int)$s2['backoff_until'] + 1; vg_state_set(['run_requests' => 0]);
vg_task();
t((int)vg_state()['backoff_n'] === 0, 'Erfolg → Rückzug zurückgesetzt');
unset($GLOBALS['__vg_now']);

// ---------------------------------------------------------------- Sitzung abgelaufen
$ne0 = (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = 'VRChat-Gruppenkonto: Sitzung abgelaufen'")->fetchColumn();
$M['mode'] = '401'; vg_state_set(['run_requests' => 0, 'run_events' => 0, 'run_posts' => 0, 'backoff_until' => 0]);
$rx = vg_task();
$acc = vg_account();
t($acc['status'] === 'expired' && $acc['jar'] === [] && strpos($rx, 'abgelaufen') !== false, 'Sitzung abgelaufen → Cookie gelöscht, alles pausiert');
$ne = (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = 'VRChat-Gruppenkonto: Sitzung abgelaufen' AND level = 'warn'")->fetchColumn();
$M['calls'] = []; vg_task(); vg_task();
t($ne === $ne0 + 1 && (int)$db->query("SELECT COUNT(*) FROM event_log WHERE action = 'VRChat-Gruppenkonto: Sitzung abgelaufen'")->fetchColumn() === $ne0 + 1 && count($M['calls']) === 0, 'Meldung genau einmal (Ereignis-Log → Discord), danach keine Aufrufe');
ob_start(); admin_vg_view($A2); $hx = ob_get_clean();
t(strpos($hx, 'Sitzung abgelaufen') !== false, 'Hinweis in der Zentrale (auch für Admins sichtbar)');
t($throws(fn() => $ma($O, 'kick', $UNL), 'abgelaufen'), 'Moderation pausiert bei abgelaufener Sitzung');
$M['mode'] = '';
vg_login($O, 'grp', $PW_VRC); vg_login_2fa($O, 'totp', '123456');
t(vg_account()['status'] === 'ok' && vg_pause_reason() === null && (int)vg_state()['expired_notified'] === 0, 'Neu anmelden → läuft wieder');

// ---------------------------------------------------------------- Zentrale über HTTP (eingebauter PHP-Server, gleiche Datenbank, ohne VRChat)
set_setting('tasks_mode', 'off');   // kein Aufgabenplaner im Testserver (der hätte keine VRChat-Attrappe)
$cfg = $GLOBALS['__db_cfg'] ?? null;
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' require "admin.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$req = function (string $path, string $jar = '', ?array $post = null) use ($port): array {
    require_once __DIR__ . '/_csrf.php';
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => array_merge(['Origin: http://127.0.0.1:' . $port], test_csrf_hdr($jar))]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
};
$jarOf = function (int $uid, string $k) use ($req, $tmp) { $jar = $tmp . '/jar_' . $k; @unlink($jar); $req('/__testlogin/' . $uid, $jar); return $jar; };
try {
    $jo = $jarOf($owner, 'o'); $ja = $jarOf($adm2, 'a'); $jm = $jarOf($mod, 'm'); $jb = $jarOf($banr, 'b');
    $r = $req('/admin.php?tab=vrcgruppe', $jo);
    t($r['code'] === 200 && preg_match('#// <img class="gn-pi" src="assets/img/pages/freunde\.svg[^>]*> Gruppenkonto#', $r['body']) === 1 && strpos($r['body'], 'value="vg_reauth"') === false && strpos($r['body'], 'value="vg_login"') !== false, 'HTTP: Besitzerin (2FA-Anmeldung) sieht direkt die Anmeldung – kein „Bestätigen“');
    $r = $req('/admin.php?tab=vrcgruppe', $ja);
    t($r['code'] === 200 && strpos($r['body'], 'Nur ansehen') !== false && strpos($r['body'], 'value="vg_reauth"') === false, 'HTTP: Admin sieht den Stand nur lesend');
    $r = $req('/admin.php', $ja, ['tab' => 'vrcgruppe', 'action' => 'vg_login', 'vrc_user' => 'grp', 'vrc_pass' => 'x']);
    t(in_array($r['code'], [302, 303], true) && strpos(urldecode($r['head']), 'Nur die Besitzerin') !== false, 'HTTP: Admin-Anmeldeversuch abgelehnt');
    $r = $req('/admin.php', $ja, ['tab' => 'vrcgruppe', 'action' => 'vg_reauth', 'password' => $PW, 'code' => '000000']);
    t(strpos(urldecode($r['head']), 'Nur die Besitzerin') !== false, 'HTTP: Admin kann sich nicht für das Gruppenkonto bestätigen');
    $r = $req('/admin.php?tab=vrcg_mod', $jm);
    t($r['code'] === 200 && strpos($r['body'], 'Moderation über das Gruppenkonto') !== false && strpos($r['body'], 'tab=vrcgruppe') !== false, 'HTTP: Moderation sieht den Bereich „Gruppen-Moderation“');
    $r = $req('/admin.php', $jb, ['tab' => 'vrcg_mod', 'action' => 'vg_mod', 'do' => 'kick', 'target' => $UNL, 'confirm' => '1']);
    t($r['code'] === 403, 'HTTP: ohne vrcgroup.moderate → 403');
    $r = $req('/admin.php', $jm, ['tab' => 'vrcg_mod', 'action' => 'vg_ban', 'do' => 'ban', 'target' => $UNL, 'confirm' => '1']);
    t($r['code'] === 403, 'HTTP: ohne vrcgroup.ban → 403');
    $r = $req('/admin.php', $jm, ['tab' => 'vrcg_mod', 'action' => 'vg_mod', 'do' => 'ban', 'target' => $UNL, 'confirm' => '1']);
    t(strpos(urldecode($r['head']), 'Unbekannte Aktion') !== false, 'HTTP: Bannen über die Moderations-Aktion nicht möglich');
    t(vg_account()['vrc_id'] === $GACC, 'HTTP: Gruppenkonto unverändert');
} finally { proc_terminate($proc); proc_close($proc); }

// ---------------------------------------------------------------- Abmelden, Aufgabe über tasks.php
$M['calls'] = []; vg_state_set(['run_requests' => 0]);
t(task_run('vrcgruppe') !== '' && $calls('GET', '/requests') === 1, 'Aufgabe „vrcgruppe“ über den Aufgabenplaner');
t($throws(fn() => vg_logout($A2), 'Nur die Besitzerin'), 'Admin kann nicht abmelden');
test_2fa_off();
t($throws(fn() => vg_logout($O), 'ohne zweiten Faktor'), 'Abmelden braucht eine 2FA-Anmeldung');
test_2fa_session((int)($owner));   // echte Bestätigung oben schon geprüft (TOTP-Schritte verbraucht)
vg_logout($O);
t(vg_account() === null && $calls('PUT', '/logout') >= 1 && vg_pause_reason() === 'Kein Gruppenkonto angemeldet.', 'Abmelden löscht das Cookie (auch bei VRChat abgemeldet)');
t($scan($PW_VRC) === [] && $scan($AUTHC) === [], 'Am Ende: Passwort und Cookie nirgends im Klartext');

ob_end_flush();
echo "\n" . ($n - $fails) . '/' . $n . ' Tests bestanden (' . $engine . ")\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
