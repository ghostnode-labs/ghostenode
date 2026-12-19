<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → „🧩 Dienste“ (inc/admin/dienste_tab.php + Auftrag „dienst“ in server_tab.php/freigabe.php).
 * Nur Mocks: Agent-Ordner, Status, RootAdmin-Liste und Darkroom-Tor-Einstellung in einem Wegwerf-Ordner – kein echter Server, kein Mastodon/
 * Pixelfed, keine echten Konten. Prüft: Whitelist + Werte (Injektion), gleiche Liste wie der Agent, nur RootAdmins/Besitzerin (normale Admins und
 * Konten ohne Recht nie), Step-up immer, Server-Code für die Besitzerin ohne RootAdmin-Eintrag, nur-RootAdmin-Aufgaben, nie Admin-App, Darkroom
 * (keine Föderation, Tor-Prüfung der handelnden Person, Registrierung nur die Besitzerin), Audit, Darstellung (4-Spalten-Raster), Einbindung.
 *   php tools/tests/dienste_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/dienste_test.php   (Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndst-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/admin/nav.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
foreach (['server_stepup' => '0', 'discord_nsfw_off' => '', 'maintenance' => '0'] as $k => $v) set_setting($k, $v);
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$writeStatus = fn(array $s) => file_put_contents(SV_DIR . '/status.json', json_encode($s + ['time' => time()]));
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['DstT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; test_2fa_off(); return current_user(true); };
$stepup = function () { $u = current_user(); test_2fa_session((int)$u['id']); };
$audits = fn(string $a) => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $db->quote($a))->fetchColumn();

// ---------- Whitelist + Werte (gleiche Regeln wie Agent und Root-Script)
$good = ['mastodon zahlen', 'pixelfed zahlen', 'darkroom zahlen', 'mastodon suche anna', 'pixelfed suche a.b-c', 'mastodon antraege', 'mastodon rolle anna_b admin',
    'mastodon rolle anna moderator', 'mastodon rolle anna keine', 'pixelfed rolle a.b admin', 'darkroom rolle x-y keine', 'mastodon sperren anna', 'pixelfed entsperren anna',
    'darkroom bestaetigen anna', 'pixelfed freigeben anna', 'mastodon domliste', 'pixelfed domliste', 'mastodon domsperren bad.example', 'pixelfed domfreigeben a-b.c.example',
    'mastodon cache', 'darkroom cache', 'mastodon medien 7', 'mastodon medien 90', 'pixelfed medien', 'darkroom medien', 'mastodon abgleich', 'darkroom abgleich',
    'mastodon einstellen reg=aus', 'mastodon einstellen reg=offen', 'pixelfed einstellen fed=an', 'pixelfed einstellen bio=2000 name=100 text=5000 album=20 bild=500 video=0 import=an reg=pruefung fed=aus',
    'darkroom einstellen reg=offen', 'darkroom einstellen bio=1 import=aus'];
$okAll = true; foreach ($good as $a) if (!dst_arg_ok($a)) { $okAll = false; echo "  nicht erkannt: $a\n"; }
t($okAll, 'gültige Dienste-Aufträge erkannt (' . count($good) . ')');
$bad = ['', 'mastodon', ' mastodon zahlen', 'mastodon zahlen ', 'mastodon  zahlen', 'mastodon zahlen x', 'nextcloud zahlen', 'Mastodon zahlen', 'mastodon tootctl',
    'mastodon suche', 'mastodon suche a;id', 'mastodon suche $(id)', 'mastodon suche `id`', 'mastodon suche -h', 'mastodon suche --help', 'mastodon suche ../x', 'mastodon suche ' . str_repeat('a', 31),
    "mastodon suche a\nid", "mastodon suche a\tb", 'mastodon suche Ä', 'mastodon rolle anna owner', 'mastodon rolle anna Admin', 'mastodon rolle a.b admin', 'mastodon rolle anna',
    'pixelfed rolle anna moderator', 'darkroom rolle anna moderator', 'pixelfed rolle -anna admin', 'pixelfed rolle .anna admin', 'mastodon sperren', 'mastodon sperren a b',
    'mastodon sperren a\'b', 'mastodon sperren a"b', 'darkroom domliste', 'darkroom domsperren bad.example', 'darkroom domfreigeben bad.example', 'mastodon domsperren Bad.Example',
    'mastodon domsperren bad', 'mastodon domsperren -bad.example', 'mastodon domsperren bad.example;id', 'mastodon domsperren *.example', 'mastodon domsperren 1.2.3.4',
    'mastodon medien', 'mastodon medien 6', 'mastodon medien 91', 'mastodon medien 07', 'pixelfed medien 30', 'mastodon cache x', 'mastodon einstellen', 'mastodon einstellen bio=500',
    'mastodon einstellen fed=an', 'mastodon einstellen reg=zu', 'pixelfed einstellen reg=aus reg=aus', 'pixelfed einstellen bio=0', 'pixelfed einstellen bio=2001', 'pixelfed einstellen bio=0125',
    'pixelfed einstellen video=-1', 'pixelfed einstellen album=21', 'pixelfed einstellen import=ja', 'pixelfed einstellen x=1', 'pixelfed einstellen bio', 'pixelfed einstellen --bio=5',
    'darkroom einstellen fed=an', 'darkroom einstellen fed=aus', 'darkroom einstellen sperre=weich', 'darkroom sperre weich', 'darkroom passwort anna', str_repeat('mastodon cache ', 30)];
$noneOk = true; foreach ($bad as $a) if (dst_arg_ok($a)) { $noneOk = false; echo '  fälschlich erlaubt: ' . json_encode($a) . "\n"; }
t($noneOk, 'Injektionsversuche/ungültige Werte abgelehnt (' . count($bad) . '; Darkroom nie Föderation, nie Domains, nie Sperre/Passwort)');
t(sv_action_known('dienst') && sv_arg_ok('dienst', 'mastodon zahlen') && !sv_arg_ok('dienst', 'mastodon zahlen;id'), 'server_tab: dienst bekannt, Argument über dst_arg_ok');
t(dst_kind('mastodon zahlen') === 'lesen' && dst_kind('mastodon sperren a') === 'aendern' && dst_kind('mastodon entsperren a') === 'su' && dst_kind('mastodon rolle a keine') === 'su'
  && dst_kind('pixelfed domsperren a.example') === 'aendern' && dst_kind('pixelfed domfreigeben a.example') === 'su' && dst_kind('pixelfed einstellen bio=200') === 'aendern'
  && dst_kind('pixelfed einstellen reg=aus') === 'aendern' && dst_kind('pixelfed einstellen reg=pruefung') === 'su' && dst_kind('pixelfed einstellen fed=an') === 'su'
  && dst_kind('pixelfed einstellen import=an') === 'su' && dst_kind('kaputt') === 'su', 'Art je Befehl: Schutz senken = nur RootAdmins (unbekannt → RootAdmin)');
t(sv_superuser_only('dienst', 'mastodon rolle a admin') && !sv_superuser_only('dienst', 'mastodon zahlen'), 'sv_superuser_only nutzt dieselbe Regel');
// gleiche Liste wie der Agent
$agent = (string)file_get_contents($root . '/server/libexec/ghostnode-agent.py');
preg_match("/DST_SET = \{(.*?)\}\n/s", $agent, $m); preg_match_all("/'([a-z]+)': \('--/", $m[1] ?? '', $mm);
$ak = $mm[1]; sort($ak); $pk = array_keys(DST_SET); sort($pk);
t($ak === $pk && str_contains($agent, "DST_USER_CMDS = ('sperren', 'entsperren', 'bestaetigen', 'freigeben')") && DST_USER_CMDS === ['sperren', 'entsperren', 'bestaetigen', 'freigeben']
  && str_contains($agent, "if act == 'dienst': return dst_action(arg)") && str_contains($agent, "if act == 'dienst': return dst_su_only(arg)"), 'gleiche Liste im Agent (Einstellungen, Konto-Befehle, Weiche + nur-RootAdmin)');

// ---------- Formular
t(dst_form_arg(['dienst' => 'mastodon', 'befehl' => 'rolle', 'name' => ' anna ', 'rolle' => 'moderator']) === 'mastodon rolle anna moderator'
  && dst_form_arg(['dienst' => 'mastodon', 'befehl' => 'medien']) === 'mastodon medien 30' && dst_form_arg(['dienst' => 'pixelfed', 'befehl' => 'domsperren', 'domain' => 'Bad.Example']) === 'pixelfed domsperren bad.example',
  'Formular → Auftrag (Name getrimmt, Domain klein, Medien Standard 30 Tage)');
t(throws(fn() => dst_form_arg(['dienst' => 'mastodon', 'befehl' => 'suche', 'name' => 'a;id'])) && throws(fn() => dst_form_arg(['dienst' => 'pixelfed', 'befehl' => 'occ']))
  && throws(fn() => dst_form_arg(['dienst' => 'nextcloud', 'befehl' => 'zahlen'])) && throws(fn() => dst_form_arg(['dienst' => 'darkroom', 'befehl' => 'domsperren', 'domain' => 'a.example']))
  && throws(fn() => dst_form_arg(['dienst' => 'pixelfed', 'befehl' => 'rolle', 'name' => 'anna', 'rolle' => 'moderator'])), 'Formular: Injektion, fremde Befehle/Dienste, Darkroom-Domains, Pixelfed-Moderator abgelehnt');
$pst = ['installed' => true, 'reg' => 'aus', 'federation' => false, 'bild_mb' => 15, 'video_mb' => 50, 'bio_len' => 125, 'name_len' => 30, 'caption_len' => 500, 'album_len' => 10, 'import' => false];
t(dst_form_arg(['dienst' => 'pixelfed', 'befehl' => 'einstellen', 'set_reg' => 'aus', 'set_fed' => 'aus', 'set_bio' => '500', 'set_bild' => '15', 'set_import' => 'aus'], $pst) === 'pixelfed einstellen bio=500'
  && throws(fn() => dst_form_arg(['dienst' => 'pixelfed', 'befehl' => 'einstellen', 'set_bio' => '125'], $pst), '/Keine Änderung/')
  && throws(fn() => dst_form_arg(['dienst' => 'pixelfed', 'befehl' => 'einstellen', 'set_bio' => '9999'], $pst)), 'Einstellungen: nur Änderungen gesendet, Bereiche geprüft');
t(throws(fn() => dst_form_arg(['dienst' => 'darkroom', 'befehl' => 'einstellen', 'set_fed' => 'an'], $pst)) && throws(fn() => dst_form_arg(['dienst' => 'mastodon', 'befehl' => 'einstellen', 'set_bio' => '900'])),
  'Einstellungen: Darkroom-Föderation und Mastodon-Grenzen nie');

// ---------- Konten
$first = auth_create('dstown' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
$OWN = (int)(auth_account()['id'] ?? $first);
$SU = auth_create('dstsu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'RootAdmin');
$ADM = auth_create('dstadm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'Admin ohne RootAdmin');
$VIEW = auth_create('dstview' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'users.view']), 'Ohne System-Recht');
$suName = (string)user_load($SU)['username'];
file_put_contents(SV_SUPERUSERS_FILE, '@' . $suName . "\n");
$mst = ['installed' => true, 'version' => 'v4.7.7', 'registrations' => 'zu', 'containers' => ['web' => true, 'sidekiq' => true]];
$writeStatus(['otp' => false, 'mastodon' => $mst, 'pixelfed' => $pst + ['version' => 'v0.15.2', 'services' => ['horizon' => true]]]);
t(roles_is_owner(user_load($OWN)) && !sv_is_superuser(user_load($OWN)) && sv_is_superuser(user_load($SU)), 'Testkonten: Besitzerin (kein RootAdmin-Eintrag) und ein RootAdmin');

$login($VIEW);
t(throws(fn() => admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'zahlen'])) && !$reqs() && !dst_tab_visible(current_user()), 'ohne Recht „System“: kein Bereich, kein Auftrag');
$login($ADM); $stepup();
$before = $audits('Dienste: abgelehnt');
t(!dst_tab_visible(current_user()) && throws(fn() => admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'zahlen']), '/RootAdmin und die Besitzerin/') && !$reqs()
  && $audits('Dienste: abgelehnt') === $before + 1, 'normaler Admin (system.manage, mit Step-up): kein Bereich, abgelehnt + protokolliert');
$writeStatus(['otp' => true, 'mastodon' => $mst]);
t(throws(fn() => sv_request('dienst', 'mastodon zahlen', '123456')) && !$reqs(), 'normaler Admin auch direkt über sv_request mit Server-Code: abgelehnt');
t(throws(fn() => admin_server_post('sv_do', ['do' => 'dienst', 'arg' => 'mastodon zahlen', 'otp' => '123456']), '/Dienste/') && throws(fn() => fg_request(current_user(), 'dienst', 'mastodon zahlen')) && !$reqs(),
  'Umwege „sv_do“ und Freigabe-Anfrage für normale Admins gesperrt');
$writeStatus(['otp' => false, 'mastodon' => $mst, 'pixelfed' => $pst + ['version' => 'v0.15.2', 'services' => ['horizon' => true]]]);

// RootAdmin
$login($SU);
t(dst_tab_visible(current_user()), 'RootAdmin: Bereich sichtbar');
t(throws(fn() => admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'zahlen']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'RootAdmin ohne Step-up: abgelehnt (auch nur lesen)');
$stepup();
$b2 = $audits('Server: Auftrag');
$msg = admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'rolle', 'name' => 'anna', 'rolle' => 'admin']);
$r = $reqs();
$lvl = $db->query("SELECT level, detail FROM audit_log WHERE action = 'Server: Auftrag' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t(count($r) === 1 && $r[0]['action'] === 'dienst' && $r[0]['arg'] === 'mastodon rolle anna admin' && $r[0]['by'] === $suName && !isset($r[0]['otp'])
  && $audits('Server: Auftrag') === $b2 + 1 && ($lvl['level'] ?? '') === 'security' && str_contains((string)$lvl['detail'], 'dienst mastodon rolle anna admin'), 'RootAdmin mit Step-up: Auftrag abgelegt (ohne Server-Code), Audit „security“');
$clear();
t(throws(fn() => sv_request('dienst', 'mastodon zahlen', '', user_load($SU)), '/Admin-App/') && !$reqs(), 'nie aus der Admin-App ($as)');
t(!dst_allowed(['preview' => 2] + current_user()), '„Ansicht als Rolle“: kein Zugang');
$html = dst_view(current_user(), json_decode((string)file_get_contents(SV_DIR . '/status.json'), true), []);
t(str_contains($html, 'class="gna-grid dst-grid"') && str_contains($html, 'panel sz-xl dst-over') && substr_count($html, 'panel sz-m dst-card') === 3 && str_contains($html, 'panel sz-m dst-out'),
  'Raster: Übersicht XL, je Dienst M, Ergebnis M');
t(str_contains($html, 'name="set_fed"') && substr_count($html, 'name="set_fed"') === 1 && !str_contains($html, '<script') && !str_contains($html, 'onsubmit=') && !str_contains($html, 'name="password" value'),
  'Föderation nur bei Pixelfed als Feld; keine Inline-Skripte');
t(str_contains($html, 'fest eingebaut') && str_contains($html, 'Fork'), 'Mastodon: Hinweis auf fest eingebaute Grenzen (Fork)');

// Besitzerin ohne Server-Eintrag: sieht den Bereich + den Befehl, Aufträge erst nach „ghostnode rootadmin besitzerin NAME“ (Agent nimmt „dienst“ nie mit Server-Code)
$login($OWN); $stepup();
$ownName = (string)user_load($OWN)['username'];
t(dst_tab_visible(current_user()), 'Besitzerin: Bereich sichtbar');
$writeStatus(['otp' => true, 'mastodon' => $mst]);
t(throws(fn() => admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'rolle', 'name' => 'anna', 'rolle' => 'admin']), '/rootadmin besitzerin/') && !$reqs(), 'Besitzerin ohne Server-Eintrag: Rollen abgelehnt, Befehl genannt');
t(throws(fn() => admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'sperren', 'name' => 'anna', 'otp' => '123456']), '/rootadmin besitzerin/') && !$reqs(), 'Besitzerin ohne Server-Eintrag: auch mit Server-Code nichts (der Agent würde es ablehnen)');
$html = dst_view(current_user(), ['mastodon' => $mst], []);
t(str_contains($html, 'ghostnode rootadmin besitzerin ' . e($ownName)) && !str_contains($html, 'name="otp"'), 'Besitzerin ohne Server-Eintrag: Hinweis mit ihrem Befehl, kein Server-Code-Feld');
// 👑 root trägt sie ein → RootAdmin für Webseite (und Agent): alles, was RootAdmins dürfen, ohne Server-Code
file_put_contents(SV_OWNER_FILE, "# Besitzerin\n@" . strtoupper($ownName) . "\n");
t(sv_owner_anchor() === roles_su_norm($ownName) && sv_is_superuser(user_load($OWN)) && roles_is_superuser(current_user()), 'Besitzerin eingetragen: RootAdmin (Name ohne @, Groß/Klein egal)');
admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'rolle', 'name' => 'anna', 'rolle' => 'admin']);
$r = $reqs();
t(count($r) === 1 && $r[0]['arg'] === 'mastodon rolle anna admin' && $r[0]['by'] === $ownName && !isset($r[0]['otp']), 'eingetragene Besitzerin: Rolle setzen geht (ohne Server-Code)');
$clear();
t(roles_su_name_blocked(strtoupper($ownName)) && !roles_su_name_blocked($ownName, $OWN), 'Name der Besitzerin für neue Konten gesperrt (eigenes Konto frei)');
// der Server-Eintrag gilt nur für das Konto, das wirklich die Besitzerin ist – nie für ein anderes Konto mit diesem Namen
file_put_contents(SV_OWNER_FILE, (string)user_load($ADM)['username'] . "\n");
t(!sv_is_superuser(user_load($ADM)) && !sv_is_superuser(user_load($OWN)), 'Server-Eintrag mit dem Namen eines anderen Kontos: niemand wird RootAdmin');
file_put_contents(SV_OWNER_FILE, $ownName . "\n" . $suName . "\n");
t(sv_owner_anchor() === '' && !sv_is_superuser(user_load($OWN)), 'zwei Namen im Eintrag: niemand (fail closed)');
file_put_contents(SV_OWNER_FILE, $ownName . "\n");
t(!sv_is_superuser(['preview' => 2] + user_load($OWN)), '„Ansicht als Rolle“: auch die eingetragene Besitzerin nicht');
// Not-Aus: Schutz senken nie (alle Dienste), lesen/sperren weiter
$login($OWN); $stepup(); set_setting('discord_nsfw_off', '1');
t(throws(fn() => admin_dst_post('dst_do', ['dienst' => 'pixelfed', 'befehl' => 'einstellen', 'set_reg' => 'offen']), '/Not-Aus/') && throws(fn() => admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'entsperren', 'name' => 'anna']), '/Not-Aus/') && !$reqs(),
  'Not-Aus: Registrierung öffnen/entsperren abgelehnt');
admin_dst_post('dst_do', ['dienst' => 'mastodon', 'befehl' => 'sperren', 'name' => 'anna']);
t(count($reqs()) === 1, 'Not-Aus: sperren geht weiter'); $clear(); set_setting('discord_nsfw_off', '');
unlink(SV_OWNER_FILE);

// ---------- 🔞 Darkroom
$conf = $tmp . '/darkroom-tor.env';
file_put_contents($conf, "DR_HOST='darkroom.site.test'\nDR_SITE='https://site.test'\nDR_KEY='" . str_repeat('Ab3', 22) . "'\n"); chmod($conf, 0640);
putenv('GN_DARKROOM_CONF=' . $conf); dr_conf(true);
file_put_contents($tmp . '/darkroom.json', json_encode(['installed' => true, 'version' => 'v0.15.2', 'reg' => 'aus', 'reg_mail' => true, 'bio_len' => 125]));
putenv('GN_DARKROOM_STATE=' . $tmp . '/darkroom.json');
$login($SU); $stepup(); $writeStatus(['otp' => false]);
t(dr_conf() !== null && dr_deny_reason(current_user()) !== '', 'Darkroom eingerichtet; RootAdmin ohne Verified 18+ darf nicht durchs Tor');
t(throws(fn() => admin_dst_post('dst_do', ['dienst' => 'darkroom', 'befehl' => 'suche', 'name' => 'anna']), '/🔞/') && throws(fn() => admin_dst_post('dst_do', ['dienst' => 'darkroom', 'befehl' => 'rolle', 'name' => 'anna', 'rolle' => 'admin']), '/🔞/')
  && !$reqs(), 'Darkroom: Konten/Rollen nur, wenn die handelnde Person selbst durchs Tor darf (RootAdmin allein reicht nicht)');
admin_dst_post('dst_do', ['dienst' => 'darkroom', 'befehl' => 'zahlen']);
t(count($reqs()) === 1 && $reqs()[0]['arg'] === 'darkroom zahlen', 'Darkroom: Zahlen (ohne Kontodaten) geht');
$clear();
t(throws(fn() => dst_request_check('darkroom einstellen reg=aus', null, ['id' => $SU] + current_user()), '/🔞/'), 'Darkroom-Registrierung: nie ohne Tor-Prüfung');
// Registrierung nur die Besitzerin (Prüfung vor der Tor-Prüfung nicht nötig – beides muss passen): Regel direkt
$src = (string)file_get_contents($root . '/inc/admin/dienste_tab.php');
t(str_contains($src, "if (\$p[1] === 'einstellen' && !roles_is_owner(\$me)) foreach (\$p[2] as \$t) if (str_starts_with(\$t, 'reg='))"), 'Darkroom-Registrierung ändert nur die Besitzerin');
$html = dst_view(current_user(), ['mastodon' => $mst], []);
preg_match('/dst-card dst-darkroom.*?<\/div><\/details><\/div>|dst-card dst-darkroom.*$/s', $html, $dm); $dh = $dm[0] ?? '';
t($dh !== '' && !str_contains($dh, 'name="set_fed"') && !str_contains($dh, 'domsperren') && str_contains($dh, 'immer aus') && str_contains($dh, 'Nur Ansicht') && str_contains($dh, 'tab=server'),
  'Darkroom-Karte: keine Föderation, keine Domains, Nur-Ansicht-Grund, Sperre nur in der Server-Karte');
$rs = [['action' => 'dienst', 'arg' => 'darkroom suche anna', 'state' => 'ok', 'out' => '@anna · #3', 'started' => 1], ['action' => 'dienst', 'arg' => 'mastodon suche bob', 'state' => 'ok', 'out' => '@bob', 'started' => 1],
    ['action' => 'backup', 'arg' => '', 'state' => 'ok', 'out' => 'x', 'started' => 1]];
$vis = dst_results_visible($rs, current_user());
t(count($vis) === 3 && $vis[0]['out'] === '' && $vis[0]['arg'] === 'darkroom …' && $vis[1]['out'] === '@bob', 'Ergebnisse: Darkroom-Ausgaben nur für Personen, die durchs Tor dürfen');
t(count(dst_results_visible($rs, user_load($ADM))) === 1, 'Ergebnisse: normale Admins sehen keine Dienste-Aufträge (auch nicht im Server-Bereich)');
t(str_contains((string)file_get_contents($root . '/inc/admin/server_tab.php'), '$res = dst_results_visible(sv_results(), current_user());'), 'Server-Bereich filtert die Ergebnisliste');
set_setting('discord_nsfw_off', '1');
t(dr_deny_reason(current_user()) === 'panik' || dr_deny_reason(current_user()) !== '', 'Not-Aus: Darkroom-Aufgaben gesperrt (Tor-Prüfung)'); set_setting('discord_nsfw_off', '');

// 🔞 Darkroom-Kontonamen nie in Protokolle/Freigabe-Listen für Personen ohne Tor
t(fg_arg_logged('dienst', 'darkroom rolle anna admin') === 'darkroom rolle [Konto] admin' && fg_arg_logged('dienst', 'darkroom suche ann') === 'darkroom suche [Konto]'
  && fg_arg_logged('dienst', 'darkroom einstellen reg=aus') === 'darkroom einstellen reg=aus' && fg_arg_logged('dienst', 'mastodon rolle anna admin') === 'mastodon rolle anna admin'
  && fg_arg_logged('logs', 'nginx') === 'nginx' && str_contains((string)file_get_contents($root . '/inc/admin/server_tab.php'), ": fg_arg_logged(\$action, \$arg);"), 'Protokoll (Audit + Freigabe-Log): Darkroom-Kontonamen → [Konto], sonst unverändert');
t(fg_dr_dienst(['action' => 'dienst', 'arg' => 'darkroom rolle a admin']) && !fg_dr_dienst(['action' => 'dienst', 'arg' => 'mastodon rolle a admin']) && !fg_dr_viewer_ok(user_load($SU)),
  'Freigabe-Liste: Darkroom-Aufgaben erkannt; RootAdmin ohne Verified 18+ sieht/entscheidet sie nicht');
$fsrc = (string)file_get_contents($root . '/inc/modules/freigabe.php'); $asrc = (string)file_get_contents($root . '/inc/modules/admindev.php');
t(str_contains($fsrc, "if (fg_dr_dienst(\$r) && !fg_dr_viewer_ok(\$u)) {") && strpos($fsrc, "if (fg_dr_dienst(\$r) && !fg_dr_viewer_ok(\$u)) {") < strpos($fsrc, '$pem = adm_pubkey_pem(')
  && str_contains($asrc, 'if (fg_dr_dienst($r)) return $drok ??= fg_dr_viewer_ok($u);'), 'Admin-App: Darkroom-Aufgaben nur sichtbar/entscheidbar mit Darkroom-Zugang (vor der Signaturprüfung)');

// ---------- Einbindung
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, '$perm_for += DST_ADMIN_ACTIONS;') && strpos($adm, '$perm_for += DST_ADMIN_ACTIONS;') < strpos($adm, 'guard_post($perm_for[$act] ?? null);')
  && str_contains($adm, 'admin_dst_post($act, $_POST)') && str_contains($adm, '(dst_tab_visible($me) ? DST_ADMIN_TABS : [])') && DST_ADMIN_ACTIONS === ['dst_do' => 'system.manage'],
  'admin.php: guard_post (CSRF + Recht) vor der Aktion; Bereich nur für RootAdmin/Besitzerin');
t(in_array('dienste', ADMIN_NAV_GROUPS['server'][2], true), 'Navigation: „Dienste“ unter „Server & Dienste“');
$dict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(str_contains($dict, '"Dienste – Übersicht"') || str_contains($dict, '"🧩 Dienste – Übersicht"'), 'Texte im Wörterbuch (i18n-build gelaufen)');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
