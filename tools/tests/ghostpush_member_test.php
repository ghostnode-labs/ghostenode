<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPush E2 (Mitglieder): Recht push.use, zentrale Sendestelle, Kanäle, Grenzen, Trennung von den Server-Warnungen, Entzug, Export,
 * Postfach als erste Quelle, Oberfläche, Migration 35. ntfy und Browser-Push sind Attrappen (kein Netz).
 *   php tools/tests/ghostpush_member_test.php   ·   php tools/ci/my.php tools/tests/ghostpush_member_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngpm-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
putenv('NEXUS_PUSH_TEST=1');
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/ghostpush_view.php';
require_once $root . '/inc/modules/inbox.php';
require_once $root . '/inc/modules/me.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp . '/data'); ob_start();
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; $p = $d . '/' . $f; is_dir($p) && !is_link($p) ? rmrf($p) : @unlink($p); } @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() ?: 'Fehler'; } }

$NTFY = ['users' => [], 'sent' => [], 'down' => false];
$GLOBALS['__gp_http'] = function (string $method, string $url, array $headers, string $body) use (&$NTFY): array {
    if ($NTFY['down']) return [0, ''];
    $path = (string)parse_url($url, PHP_URL_PATH); $j = json_decode($body, true) ?: [];
    if ($path === '/v1/users' && $method === 'POST') { $NTFY['users'][$j['username']] = true; return [200, '{}']; }
    if ($path === '/v1/users/access') return [200, '{}'];
    if ($path === '/v1/users' && $method === 'DELETE') { unset($NTFY['users'][$j['username']]); return [200, '{}']; }
    if ($path === '/v1/users' && $method === 'GET') return [200, json_encode(array_merge([['username' => 'gn-admin']], array_map(fn($u) => ['username' => $u], array_keys($NTFY['users']))))];
    if ($path === '/' && $method === 'POST') { $NTFY['sent'][] = $j; return [200, '{}']; }
    return [404, ''];
};
$WEB = ['sent' => [], 'fail' => false, 'throw' => false];
$GLOBALS['__gp_webpush'] = function (int $uid, array $payload) use (&$WEB): int {
    if ($WEB['throw']) throw new RuntimeException('kaputt');
    if ($WEB['fail']) return 0;
    $WEB['sent'][] = [$uid, $payload]; return 1;
};
$env = $tmp . '/ntfy.env';
file_put_contents($env, "PUSH_URL='https://push.site.test'\nPUSH_LOCAL='http://127.0.0.1:18140'\nPUSH_ADMIN_TOKEN='tk_" . str_repeat('a', 29) . "'\nPUSH_SEND_TOKEN='tk_" . str_repeat('b', 29) . "'\nPUSH_SITE='https://site.test'\n");

$db = site_db();
$tag = bin2hex(random_bytes(3));
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('gpo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$rid = fn(string $where) => (int)$db->query("SELECT id FROM roles WHERE $where ORDER BY id LIMIT 1")->fetchColumn();
$member = $rid("name = 'Mitglied'");
$M = auth_create('mia' . $tag, 'Test-Passwort-123!', $member, 'Mia');
$N = auth_create('noa' . $tag, 'Test-Passwort-123!', $member, 'Noa');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['OhnePush' . $tag]); $bare = (int)$db->lastInsertId();
$X = auth_create('xen' . $tag, 'Test-Passwort-123!', $bare, 'Xen');
test_2fa_account($oid);
$load = fn(int $id) => user_load($id);
$count = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
$p256 = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']))['ec'];
$key = ['p256dh' => wp_b64u("\4" . str_pad($p256['x'], 32, "\0", STR_PAD_LEFT) . str_pad($p256['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => wp_b64u(random_bytes(16))];
$ep = fn(string $name) => 'http://127.0.0.1:9/' . $name . $tag;
$sub = fn(int $uid, string $name, string $ua = 'PC · Firefox', string $for = 'gp') => webpush_save($uid, ['endpoint' => $ep($name), 'keys' => $key], $ua, $for);
$T = strtotime('2027-05-10 12:00:00 Europe/Berlin');
$GLOBALS['__gp_now'] = $T;
$GLOBALS['__gp_web'] = true;   // wie eine Webanfrage: nur einreihen, zugestellt wird mit gpush_flush()
$reset = function () use ($db, &$WEB, &$NTFY) { foreach (['gp_web', 'gp_queue', 'gp_throttle'] as $tb) $db->exec("DELETE FROM $tb"); $WEB['sent'] = []; $NTFY['sent'] = []; $GLOBALS['__gp_now'] += 100000; $GLOBALS['__gp_now'] = strtotime(date('Y-m-d', $GLOBALS['__gp_now']) . ' 12:00:00'); };
date_default_timezone_set('Europe/Berlin');

// ---- Migration 35 und Recht
t($count('PRAGMA user_version') >= 35 && in_array('gp_web', db_tables($db), true), 'Migration 35 (' . (db_is_mysql() ? 'MySQL' : 'SQLite') . ')');
$with = $db->query("SELECT r.id FROM roles r JOIN role_permissions p ON p.role_id = r.id WHERE p.permission = 'push.use'")->fetchAll(PDO::FETCH_COLUMN);
t(in_array($member, array_map('intval', $with), true) && !$count("SELECT COUNT(*) FROM roles r JOIN role_permissions p ON p.role_id = r.id WHERE p.permission = 'push.use' AND r.kind <> 'normal'"), 'push.use: Mitglied ja, nie Gast/Trenner/verwaltete Rollen');
t(!uperm_needs_2fa('push.use'), 'push.use ist kein Verwaltungsrecht');
t(gpush_member_ok($M) && !gpush_member_ok($X) && gpush_member_ok($oid), 'Mitglied ja, Rolle ohne Recht nein, Besitzerin ja');
$db->exec("UPDATE users SET active = 0 WHERE id = $N"); $a = gpush_member_ok($N); $db->exec("UPDATE users SET active = 1 WHERE id = $N");
t(!$a && !gpush_eligible($M), 'deaktiviert nein; Mitglied bekommt nie Server-Warnungen');

// ---- ohne ntfy: der Browser-Weg läuft trotzdem
putenv('GN_PUSH_ENV=' . $tmp . '/fehlt.env');
t(gpush_send($M, 'post_neu') === 0, 'ohne Gerät: nichts');
$sub($M, 'mia1');
t(gpush_send($M, 'post_neu') === 1 && gpush_flush() === 1 && $WEB['sent'][0][0] === $M, 'Browser ohne ntfy: zugestellt');
t($WEB['sent'][0][1] === ['title' => 'GhostNode', 'body' => 'Neue Nachricht im Postfach.', 'tag' => 'post_neu', 'url' => 'postfach.php'], 'neutraler Titel und Text, Klick ins Postfach');
t(gpush_send($M, 'backup_fehler') === 0 && gpush_send($M, 'quatsch') === 0 && gpush_melden('post_neu') === 0, 'gpush_send nimmt nur Mitglieder-Arten, gpush_melden nur Warnungen');
t(!array_filter(GPUSH_MEMBER_ARTEN, fn($a) => preg_match('/18|nsfw|adult|darkroom|erotik|%/i', $a[1])), 'keine Mitglieder-Art mit 18+-Bezug oder Platzhalter');
t(gpush_send($X, 'post_neu') === 0, 'ohne Recht: nichts');
$reset();
gpush_send($M, 'post_neu');
$GLOBALS['__gp_now'] += 60;
t(gpush_send($M, 'post_neu') === 0 && $count('SELECT COUNT(*) FROM gp_web') === 1, 'Mindestabstand: eine wartende Meldung');
t(gpush_tick() === ['installed' => false] && count($WEB['sent']) === 1, 'Server-Lauf ohne ntfy stellt den Browser-Weg zu');

// ---- ntfy-App
putenv('GN_PUSH_ENV=' . $env);
$reset();
$res = gpush_me_action($load($M), ['do' => 'add', 'name' => 'Mias Handy']);
t($res['neu'] && $count("SELECT warn FROM gp_devices WHERE user_id = $M") === 0, 'Mitglied legt ohne Zwei-Faktor ein Gerät an (ohne Server-Warnungen)');
t(gpush_send($M, 'post_neu') === 2 && gpush_flush() === 2 && count($NTFY['sent']) === 1 && count($WEB['sent']) === 1, 'beide Kanäle');
$m = $NTFY['sent'][0];
t($m['title'] === 'GhostNode' && $m['message'] === 'Neue Nachricht im Postfach.' && $m['priority'] === 3 && $m['click'] === 'https://site.test/postfach.php', 'ntfy: neutral, normale Stufe, Klick ins Postfach');
$reset(); $NTFY['sent'] = [];
t(gpush_melden('backup_fehler') === 0 && gpush_melden('dienst_aus', 'bot') === 0 && gpush_melden('test', '', $M) === 0, 'Server-Warnungen erreichen Mitglieder-Geräte nie');
$db->prepare('INSERT INTO gp_queue (device_id, art, ref, created, not_before, state) SELECT id, \'backup_fehler\', \'\', ?, ?, \'neu\' FROM gp_devices WHERE user_id = ?')->execute([gpush_now(), gpush_now(), $M]);
t(gpush_flush() === 0 && !$NTFY['sent'] && !$count('SELECT COUNT(*) FROM gp_queue'), 'auch ein untergeschobener Eintrag wird verworfen');
file_put_contents(SV_SUPERUSERS_FILE, '@' . user_load($M)['username'] . "\n"); test_2fa_account($M);
t(gpush_eligible($M) && gpush_melden('backup_fehler') === 0, 'später RootAdmin: das alte Gerät bekommt trotzdem keine Warnungen');
test_2fa_session($M); test_2fa_off();
t(str_contains(err(fn() => gpush_me_action($load($M), ['do' => 'webadd'])), 'Zwei-Faktor'), 'Besitzerin/RootAdmin: Änderungen weiter nur mit Zwei-Faktor-Anmeldung');
file_put_contents(SV_SUPERUSERS_FILE, "\n");

// ---- Kategorien, Kanäle, Ruhezeit
$reset();
gpush_me_action($load($M), ['do' => 'mprefs', 'ch_web' => '1', 'ch_app' => '1']);
t(gpush_send($M, 'post_neu') === 0, 'Kategorie aus: nichts');
t(gpush_send($M, 'probe') === 2, 'Testmeldung geht unabhängig von der Kategorie');
$reset(); gpush_member_prefs_save($M, ['m_nachricht' => '1', 'ch_app' => '1']);
t(gpush_send($M, 'post_neu') === 1 && !$count('SELECT COUNT(*) FROM gp_web'), 'Browser-Kanal aus: nur ntfy');
$reset(); gpush_member_prefs_save($M, ['m_nachricht' => '1', 'ch_web' => '1']);
t(gpush_send($M, 'post_neu') === 1 && !$count('SELECT COUNT(*) FROM gp_queue'), 'ntfy-Kanal aus: nur Browser');
$reset(); gpush_member_prefs_save($M, ['m_nachricht' => '1', 'ch_web' => '1', 'ch_app' => '1', 'quiet_from' => '22:00', 'quiet_to' => '08:00']);
$GLOBALS['__gp_now'] = strtotime('2027-07-01 23:00:00 Europe/Berlin');
t(gpush_send($M, 'post_neu') === 2 && gpush_flush() === 0, 'Ruhezeit: wartet');
$GLOBALS['__gp_now'] = strtotime('2027-07-02 08:00:01 Europe/Berlin');
t(gpush_flush() === 2, '… und kommt danach');
gpush_member_prefs_save($M, ['m_nachricht' => '1', 'ch_web' => '1', 'ch_app' => '1', 'quiet_from' => '08:00', 'quiet_to' => '23:00']);
$reset(); gpush_send($M, 'post_neu'); $GLOBALS['__gp_now'] += 39600 + 60;
t(gpush_flush() === 2, 'lange Ruhezeit (über 12 h Wartezeit): Meldung verfällt nicht');
gpush_member_prefs_save($M, ['m_nachricht' => '1', 'ch_web' => '1', 'ch_app' => '1']);
gpush_prefs_save($M, ['cat_backup' => '1']);
t(gpush_prefs($M)['member']['nachricht'] && gpush_prefs($M)['cats']['backup'] && !gpush_prefs($M)['cats']['update'], 'beide Einstellungsblöcke überschreiben sich nicht');

// ---- Obergrenzen, Störungen
$reset(); $sum = 0;
$GLOBALS['__gp_now'] = strtotime('2027-08-01 00:00:00 Europe/Berlin');
for ($i = 0; $i < GPUSH_MEMBER_DAY_CAP + 5; $i++) { $GLOBALS['__gp_now'] += 301; $sum += gpush_send($M, 'post_neu') ? 1 : 0; gpush_flush(); }
t($sum === GPUSH_MEMBER_DAY_CAP, "Tagesgrenze je Person ($sum)");
t(!$count("SELECT COUNT(*) FROM gp_throttle WHERE user_id = $M AND k = 'tag'"), '… eigener Zähler, die Server-Warnungen behalten ihr Kontingent');
$reset(); $NTFY['down'] = true; $WEB['fail'] = true;
gpush_send($M, 'post_neu');
t(gpush_flush() === 0 && $count('SELECT tries FROM gp_web') === 1 && $count('SELECT tries FROM gp_queue') === 1, 'beide Wege gestört: Wiederholung später');
foreach (GPUSH_BACKOFF as $w) { $GLOBALS['__gp_now'] += $w + 1; gpush_flush(); }
t(!$count('SELECT COUNT(*) FROM gp_web') && !$count('SELECT COUNT(*) FROM gp_queue'), '… und irgendwann aufgegeben');
$reset(); $WEB['fail'] = false; $WEB['throw'] = true;
t(err(function () use ($M) { gpush_send($M, 'post_neu'); gpush_flush(); }) === '' && $count('SELECT tries FROM gp_web') === 1, 'Fehler beim Versand stoppt nichts');
$NTFY['down'] = false; $WEB['throw'] = false;

// ---- Wartung: Mitglieder ruhen, Server-Warnungen laufen
$reset(); test_2fa_session($oid);
gpush_device_add($oid, 'Chefin');
set_setting('maintenance', '1');
gpush_send($M, 'post_neu'); gpush_melden('backup_fehler');
t(gpush_flush() === 1 && $NTFY['sent'][0]['message'] === GPUSH_ARTEN['backup_fehler'][1] && !$WEB['sent'], 'Wartung: nur die Server-Warnung geht hinaus');
set_setting('maintenance', '0');
t(gpush_flush() === 2, '… danach der Rest');

// ---- Höchstens 5 Geräte je Konto (ntfy + Browser)
$reset();
for ($i = gpush_device_count($M); $i < 5; $i++) $sub($M, 'voll' . $i);
t(gpush_device_count($M) === 5 && str_contains(err(fn() => $sub($M, 'zuviel')), 'Höchstens') && str_contains(err(fn() => gpush_device_add($M, 'x')), 'Höchstens'), 'sechstes Gerät: abgelehnt (Browser und App)');
t(err(fn() => $sub($M, 'mia1', 'neu')) === '' && gpush_device_count($M) === 5, 'bekannter Browser darf sich erneuern');

// ---- fremde Nummern, „Ansicht als Rolle“, fehlendes Recht
$mSub = (int)webpush_list($M)[0]['id']; $mDev = (int)gpush_devices($M)[0]['id'];
gpush_me_action($load($N), ['do' => 'webdel', 'id' => (string)$mSub]); gpush_me_action($load($N), ['do' => 'remove', 'id' => (string)$mDev]);
t(gpush_device_count($M) === 5, 'fremde Nummern sind wirkungslos');
$pv = $load($M); $pv['preview'] = ['role' => 'x'];
t(str_contains(err(fn() => gpush_me_action($pv, ['do' => 'remove', 'id' => (string)$mDev])), 'nichts ändern') && gpush_device_count($M) === 5, '„Ansicht als Rolle“: keine Aktion');
t(str_contains(err(fn() => gpush_me_action($load($X), ['do' => 'test'])), 'Berechtigung') && !gpush_view_ok($load($X)), 'ohne Recht: kein Bereich, keine Aktion');
t(str_contains(err(fn() => gpush_me_action($load($N), ['do' => 'prefs'])), 'Berechtigung'), 'Server-Warnungen: Mitglieder nie');

// ---- Oberfläche
ob_start(); gpush_me_view($load($M), null); $h = ob_get_clean();
t(str_contains($h, 'data-gp-webon') && str_contains($h, 'CLOUD Act') && substr_count($h, 'btn-gold') === 1 && !preg_match('/<script|\son[a-z]+=/i', $h), 'Mitglied: Browser-Knopf mit US-Hinweis, eine Hauptaktion, keine Inline-Skripte');
t(!str_contains($h, 'Server-Warnungen') && !str_contains($h, 'ghostnode push') && !str_contains($h, 'zugestellt<br>') && !str_contains($h, '127.0.0.1'), 'Mitglied: keine Server-Warnungen, keine Zahlen, keine Push-Adressen');
ob_start(); gpush_me_view($pv, null); $h = ob_get_clean();
t(str_contains($h, 'nur lesen') && !preg_match('/<button(?![^>]*(disabled|data-gp-copy))[^>]*>/', $h), '„Ansicht als Rolle“: alle Knöpfe gesperrt');
ob_start(); gpush_me_view($load($X), null); t(ob_get_clean() === '', 'ohne Recht: nichts');
t(gpush_provider('https://fcm.googleapis.com/x') === 'Google' && gpush_provider('https://updates.push.services.mozilla.com/x') === 'Mozilla' && gpush_provider('https://web.push.apple.com/x') === 'Apple'
  && gpush_provider('https://wns2-par02p.notify.windows.com/x') === 'Microsoft' && gpush_provider('https://evil-apple.com.example/x') === '', 'Anbieter-Kennzeichnung');

// ---- Export
$ex = json_encode(me_export($load($M)), JSON_UNESCAPED_UNICODE);
$gp = json_encode(me_export($load($M))['ghostpush'] ?? []);
t(str_contains($gp, 'PC') && str_contains($gp, 'Mias Handy') && !str_contains($gp, $key['p256dh']) && !str_contains($gp, $key['auth']) && !str_contains($gp, 'gn_') && !str_contains($gp, '127.0.0.1'), 'Export: Namen und Einstellungen, nie Adressen, Schlüssel oder Thema');

// ---- Postfach als erste Quelle
$reset();
$mail = "From: Geheim Person <geheim@example.org>\r\nSubject: Streng vertraulich Betreffmarke\r\nMessage-ID: <a$tag@example.org>\r\n\r\nInhaltsmarke\r\n";
set_setting('inbox_domain', 'post.site.test');
t(inbox_deliver($mail, 'u' . $M . '@post.site.test', $T) === 0 && $count('SELECT COUNT(*) FROM gp_web') === count(webpush_list($M, 'gp')), 'neue Mail: Hinweis eingereiht');
gpush_flush();
$all = json_encode([$WEB['sent'], $NTFY['sent']]);
t($WEB['sent'] && $NTFY['sent'] && !preg_match('/Geheim|vertraulich|Betreffmarke|Inhaltsmarke|example\.org/', $all), 'Hinweis ohne Absender, Betreff oder Inhalt (Web ' . count($WEB['sent']) . ', App ' . count($NTFY['sent']) . ')');
$reset(); $db->exec('ALTER TABLE gp_web RENAME TO gp_web_weg');
$code = inbox_deliver(str_replace('<a', '<b', $mail), 'u' . $M . '@post.site.test', $T);
$db->exec('ALTER TABLE gp_web_weg RENAME TO gp_web');
t($code === 0 && $count("SELECT COUNT(*) FROM inbox_mail WHERE user_id = $M") === 2, 'kaputte Push-Ablage stoppt das Postfach nicht');
$reset(); $NTFY['down'] = true; unset($GLOBALS['__gp_web']);   // wie die Postfix-Zustellung (Kommandozeile): sofort
t(inbox_deliver(str_replace('<a', '<c', $mail), 'u' . $M . '@post.site.test', $T) === 0 && count($WEB['sent']) === count(webpush_list($M, 'gp')), 'ntfy ausgefallen: Postfach und Browser laufen weiter');
$NTFY['down'] = false; $GLOBALS['__gp_web'] = true;
t(count(tasks_defs_check()) === 2, 'Aufgabe „ghostpush“ vorhanden');
function tasks_defs_check(): array { require_once __DIR__ . '/../../inc/core/tasks.php'; $s = (string)file_get_contents(__DIR__ . '/../../inc/core/tasks.php'); return array_filter([str_contains($s, "'ghostpush' => ["), str_contains($s, "case 'ghostpush':")]); }

// ---- Entzug
$reset();
$ntfyUser = (string)$db->query("SELECT ntfy_user FROM gp_devices WHERE user_id = $M")->fetchColumn();
user_bump_sessions($M, true);
t(gpush_device_count($M) === 5, 'reiner Rollenwechsel behält die Geräte');
gpush_send($M, 'post_neu');
user_bump_sessions($M);
t(gpush_device_count($M) === 0 && !isset($NTFY['users'][$ntfyUser]) && !$count('SELECT COUNT(*) FROM gp_web'), 'alle abmelden/Bann/Deaktivierung: Browser, ntfy und Warteschlange weg');
$sub($N, 'noa'); gpush_device_add($N, 'Noas Handy');
$db->prepare("DELETE FROM role_permissions WHERE role_id = ? AND permission = 'push.use'")->execute([$member]);
t(gpush_send($N, 'post_neu') === 0, 'Recht abgeschaltet: sofort nichts mehr');
gpush_reconcile();
t(!gpush_devices($N) && count(webpush_list($N)) === 1, '… ntfy-Zugang entfernt, Browser-Abo (auch für VRC Nexus) bleibt');
$db->prepare("INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, 'push.use')")->execute([$member]);
$sub($M, 'weg'); gpush_device_add($M, 'weg');
gpush_send($M, 'probe');
konto_loeschen($load($M));
t(!$count("SELECT COUNT(*) FROM gp_devices WHERE user_id = $M") && !$count("SELECT COUNT(*) FROM push_subs WHERE user_id = $M") && !$count("SELECT COUNT(*) FROM gp_web WHERE user_id = $M")
  && !$count("SELECT COUNT(*) FROM gp_throttle WHERE user_id = $M") && setting('gp_prefs_' . $M, '') === '', 'Kontolöschung: alles weg');

// ---- Aufstieg von Stand 34: vorhandene Geräte behalten die Warnungen, Abos beide Zwecke, Recht wird nachgetragen
test_2fa_session($oid);
$db->exec('DELETE FROM gp_web'); $db->exec('DROP TABLE gp_web'); $db->exec('ALTER TABLE gp_devices DROP COLUMN warn');
$db->exec('ALTER TABLE push_subs DROP COLUMN nexus'); $db->exec('ALTER TABLE push_subs DROP COLUMN gp'); $db->exec('DELETE FROM push_subs');
$db->prepare("INSERT INTO push_subs (user_id, endpoint, p256dh, auth, ua, created) VALUES (?, ?, 'x', 'y', 'Alt', 1)")->execute([$oid, $ep('alt')]);
$db->exec("DELETE FROM role_permissions WHERE permission = 'push.use'");
$db->prepare("INSERT INTO gp_devices (user_id, name, ntfy_user, topic, created, state) VALUES (?, 'Alt', ?, 'x', ?, 'ok')")->execute([$oid, 'gn-geraet-alt' . $tag, gpush_now()]);
$db->exec('PRAGMA user_version = 34');
site_migrate($db);
t($count("SELECT warn FROM gp_devices WHERE name = 'Alt'") === 1 && $count('SELECT COUNT(*) FROM gp_web') === 0 && $count("SELECT COUNT(*) FROM role_permissions WHERE role_id = $member AND permission = 'push.use'") === 1, 'Aufstieg 34 → 35');
t($count("SELECT COUNT(*) FROM push_subs WHERE ua = 'Alt' AND nexus = 1 AND gp = 1") === 1, 'vorhandenes Browser-Abo: VRC Nexus und Postfach-Hinweis bleiben');
$db->exec("DELETE FROM role_permissions WHERE role_id = $member AND permission = 'push.use'");
site_migrate($db);
t(!$count("SELECT COUNT(*) FROM role_permissions WHERE role_id = $member AND permission = 'push.use'"), 'entzogenes Recht bleibt entzogen');

require __DIR__ . '/_ghostpush_review.php';

rmrf($tmp);
ob_end_flush();
echo "\n" . ($n - $fails) . " von $n Tests ok\n";
exit($fails ? 1 : 0);
