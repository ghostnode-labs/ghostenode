<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: GhostMail-Postfach beantragen (inc/modules/mailreg.php, inc/admin/mailreg_tab.php, Einbau in admin.php/me.php/nav.php/mailcow.php).
 * Namens-Regeln (erlaubte Zeichen, Länge, reservierte Namen, Team-Postfächer, Ähnlichkeiten, fremde Konten), Grenzen (2FA, Alter, ein Postfach je
 * Konto, Tageslimit), Genehmigung (Modus Prüfung/automatisch, Rechte, Selbst-Genehmigung, Ablehnung, Audit), Anlegen über die Mailcow-API
 * (Reihenfolge aus → Sende-Grenze → an, zweite Domain, Fehler + Wiederholung), Passwort (nur eigenes, 2FA-Anmeldung, nie gespeichert),
 * Konto-Stand nachziehen, Sperren/Entsperren, Einstellungen, Karten ohne Geheimnisse.
 * Nur Attrappen: Mailcow-API im Speicher, Wegwerf-Ordner, erfundene Konten – kein Netz, kein echtes Mailcow.
 *   php tools/tests/mailreg_test.php              (SQLite)
 *   php tools/ci/my.php tools/tests/mailreg_test.php  (MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmrg-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('INBOX_SUPERUSERS_FILE', $tmp . '/superusers');
define('SV_SUPERUSERS_FILE', $tmp . '/sv-superusers');
define('MCOW_ENV_FILE', $tmp . '/mailcow.env');
$_SERVER['REMOTE_ADDR'] = '203.0.113.50';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require __DIR__ . '/_2fa.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/core/accounts.php';
require __DIR__ . '/../../inc/modules/bans.php';
require __DIR__ . '/../../inc/admin/mailreg_tab.php';
require __DIR__ . '/../../inc/admin/nav.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$root = dirname(__DIR__, 2);
$now = time();
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$sfx = bin2hex(random_bytes(2));
$PW = 'Test-Passwort-123!';
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MR' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rNone = $mkrole([]); $rAdm = $mkrole(['mail.admin']); $rSys = $mkrole(['mail.admin', 'system.manage']);

$OWN = auth_create('besitzerin' . $sfx, $PW, 1, 'Die Besitzerin');
$UA = auth_create('anna' . $sfx, $PW, $rNone, 'Anna Beispiel');
$UB = auth_create('bert' . $sfx, $PW, $rNone, 'Bert');          // ohne 2FA
$UC = auth_create('cora' . $sfx, $PW, $rNone, 'Cora');
$AD = auth_create('verwalter' . $sfx, $PW, $rAdm, 'Verwalter');   // mail.admin
$SY = auth_create('sysadm' . $sfx, $PW, $rSys, 'Sysadm');         // mail.admin + system.manage
$UD = auth_create('dirk' . $sfx, $PW, $rNone, 'Dirk'); $UK = auth_create('kai' . $sfx, $PW, $rNone, 'Kai');
foreach ([$UA, $UC, $AD, $SY, $UD, $UK] as $x) test_2fa_account($x);
$L = fn(int $id) => user_load($id);
set_setting('inbox_domain', 'post.example.org'); set_setting('mail_domain', 'example.org');
file_put_contents(INBOX_SUPERUSERS_FILE, "# leer\n"); file_put_contents(SV_SUPERUSERS_FILE, "# leer\n");

// ---------- Schalter ohne Mailcow ----------
t(!mrg_enabled() && throws(fn() => mrg_request($L($UA), ['name' => 'annabox', 'domain' => 'example.org', 'rules' => '1']), '/nicht verf/'), 'ohne mailcow.env: Funktion aus, kein Antrag');
$KEY = 'k-' . bin2hex(random_bytes(16)); $MPW = bin2hex(random_bytes(20));
$env = "MCOW_API_URL='http://127.0.0.1:18097'\nMCOW_API_KEY='$KEY'\nMCOW_HOST='mail.example.org'\nMCOW_LIVE='0'\nMCOW_MASTER_USER='gnmaster01'\nMCOW_MASTER_PASS='$MPW'\n";
file_put_contents(MCOW_ENV_FILE, $env); mcow_env(true);
t(mcow_installed() && mrg_enabled() && mrg_domains() === ['example.org'], 'mit Mailcow: Vorgabe-Domain = Hauptdomain');
set_setting('mailreg_domains', 'example.org, SPUKPOST.de, post.example.org, kaputt, example.org');
t(mrg_domains() === ['example.org', 'spukpost.de'], 'Domain-Liste: klein geschrieben, ohne Doppelte, ohne post.<domain> und ohne Ungültiges (zweite Domain wählbar)');

// ---------- Tabelle ----------
mrg_schema();
t(!array_diff(['user_id', 'lpart', 'dom', 'address', 'status', 'slot', 'quota_mb', 'mc_state', 'tries', 'last_err', 'note', 'decided_by', 'decided_at', 'pw_set', 'created', 'updated'], db_columns($db, 'mailreg_requests')), 'Tabelle mailreg_requests angelegt (' . $engine . ')');

// ---------- Namen ----------
$ok = fn(string $l, int $uid = 0, string $d = 'example.org') => !throws(fn() => mrg_check_local($l, $uid ?: $UA, $d));
t($ok('anna.box') && $ok('a-b_c9') && $ok('Anna.Box') && mrg_check_local('  Anna.Box ', $UA) === 'anna.box', 'gültige Namen (Groß/klein egal, wird klein)');
t(!$ok('ab') && !$ok(str_repeat('a', 33)) && !$ok('') && $ok(str_repeat('a', 32)), 'Länge 3–32');
t(!$ok('.anna') && !$ok('anna.') && !$ok('an..na') && !$ok('an-.na') && !$ok('an na') && !$ok('änna') && !$ok('anna+x') && !$ok('anna@x') && !$ok('anna/x') && !$ok("an\nna"), 'Zeichen: nur a–z, 0–9 und einzelne . _ -, nicht am Rand, keine Umlaute/Leerzeichen/+/@');
$res = ['admin', 'postmaster', 'abuse', 'root', 'info', 'contact', 'support', 'noreply', 'no-reply', 'team', 'hostmaster', 'webmaster', 'security', 'dmarc', 'mail', 'mailer-daemon', 'ghostnode', 'moderator'];
$bad = []; foreach ($res as $r) if ($ok($r)) $bad[] = $r;
t($bad === [], 'reservierte Namen (admin, postmaster, abuse, root, info, contact, support, noreply, team …) abgelehnt' . ($bad ? ' – offen: ' . implode(',', $bad) : ''));
$bad = []; foreach (array_keys(TEAM_BOXES) as $r) if ($ok($r)) $bad[] = $r;
foreach (MCOW_ADMIN_ALIASES as $r) if ($ok($r)) $bad[] = $r;
foreach (USERNAME_RESERVED as $r) if ($ok($r)) $bad[] = $r;
t($bad === [], 'alle Team-Postfach-, Admin-Alias- und gesperrten Benutzernamen sind reserviert' . ($bad ? ' – offen: ' . implode(',', $bad) : ''));
$bad = []; foreach (['a.d.m.i.n', 'adm1n', 'adm-in', 'r00t', 'n0reply', 'no_reply', 'p0stmaster', 'ad_min', 'administrator', 'admin-anna', 'anna-admin', 'support.anna', 'info.anna', 'team-x', 'anna.moderator', 'ghostnode-x', 'security2', 'test.anna', 'u123', 'u99999'] as $r) if ($ok($r)) $bad[] = $r;
t($bad === [], 'Ähnlichkeiten/Verwechslung (a.d.m.i.n, adm1n, r00t, admin-x, x-admin, support.x, u<ID> …) abgelehnt' . ($bad ? ' – offen: ' . implode(',', $bad) : ''));
t($ok('annabox') && !$ok('supporterin'), '„support…“ als Anfang gesperrt (auch supporterin), normale Namen frei');
t(!$ok('bert' . $sfx, $UA) && $ok('bert' . $sfx, $UB, 'spukpost.de') && !$ok('b.e.r.t' . $sfx, $UA) && !$ok('BERT' . $sfx, $UA), 'Benutzername eines anderen Kontos nie (auch mit Trennzeichen/Großbuchstaben); der eigene darf auf einer anderen Domain');
t(!$ok('annabeispiel', $UB) && $ok('annabeispiel', $UA), 'Anzeigename eines anderen Kontos nie');
$db->prepare("INSERT INTO inbox_alias (user_id, local, expires) VALUES (?, ?, ?)")->execute([$UC, 'cora.alt', $now + 86400]);
t(!$ok('cora.alt', $UA) && $ok('cora.alt', $UC), 'alter Name eines anderen Kontos (Alias, 90 Tage) belegt');
t(mrg_reserved_set() === array_values(array_unique(mrg_reserved_set())) && in_array('noreply', mrg_reserved_set(), true), 'Liste der reservierten Namen ohne Doppelte');

// ---------- Mailcow-Attrappe ----------
$mc = ['domains' => ['example.org'], 'boxes' => [], 'rl' => [], 'calls' => [], 'fail' => '', 'bad' => 0, 'dkim' => ['example.org' => 'v=DKIM1;p=ABC']];
$api = function (string $method, string $url, array $headers, ?string $body) use (&$mc, $KEY) {
    $path = (string)preg_replace('#^http://127\.0\.0\.1:18097/api/v1/#', '', $url);
    $mc['calls'][] = [$method, $path, $body];
    if (!in_array('X-API-Key: ' . $KEY, $headers, true) || !in_array('Host: mail.example.org', $headers, true)) { $mc['bad']++; return [401, '{}']; }
    $in = $body !== null ? json_decode($body, true) : null;
    $ok = fn() => [200, json_encode([['type' => 'success', 'log' => ['x', $in], 'msg' => ['ok']]])];
    $no = fn(string $m) => [200, json_encode([['type' => 'danger', 'log' => ['x', $in], 'msg' => [$m, 'geheim-im-log']]])];
    if ($mc['fail'] !== '' && strpos($path, $mc['fail']) !== false) return $no('object_exists');
    if ($method === 'GET') {
        if ($path === 'get/domain/all') return [200, json_encode(array_map(fn($x) => ['domain_name' => $x, 'active' => 1], $mc['domains']))];
        if (strpos($path, 'get/mailbox/') === 0) { $a = substr($path, 12); return [200, isset($mc['boxes'][$a]) ? json_encode($mc['boxes'][$a]) : '{}']; }
        if (strpos($path, 'get/dkim/') === 0) { $d = substr($path, 9); return [200, isset($mc['dkim'][$d]) ? json_encode(['dkim_txt' => $mc['dkim'][$d]]) : '{}']; }
        return [404, ''];
    }
    if ($path === 'add/mailbox') {
        $u = $in['local_part'] . '@' . $in['domain'];
        if (isset($mc['boxes'][$u])) return $no('object_exists');
        $mc['boxes'][$u] = ['username' => $u, 'name' => $in['name'], 'active' => (int)$in['active'], 'quota' => $in['quota'], 'authsource' => $in['authsource'], 'pw' => $in['password'], 'order' => count($mc['calls'])];
        return $ok();
    }
    if ($path === 'edit/rl-mbox') { foreach ($in['items'] as $u) { if (!isset($mc['boxes'][$u])) return $no('access_denied'); $mc['boxes'][$u]['rl'] = $in['attr']; $mc['boxes'][$u]['rl_order'] = count($mc['calls']); } return $ok(); }
    if ($path === 'edit/mailbox') { foreach ($in['items'] as $u) { if (!isset($mc['boxes'][$u])) return $no('access_denied'); foreach ($in['attr'] as $k => $v) $mc['boxes'][$u][$k === 'password' ? 'pw' : $k] = $v; if (isset($in['attr']['active']) && $in['attr']['active'] === 1) $mc['boxes'][$u]['on_order'] = count($mc['calls']); } return $ok(); }
    return [404, ''];
};
$writes = function () use (&$mc) { $w = array_values(array_filter($mc['calls'], fn($c) => $c[0] !== 'GET')); $mc['calls'] = []; return $w; };
$audAll = function () use ($db) { $s = ''; foreach ($db->query('SELECT action, detail FROM audit_log')->fetchAll(PDO::FETCH_ASSOC) as $r) $s .= $r['action'] . ' ' . $r['detail'] . "\n"; return $s; };
$act = fn(int $id) => $L($id);

// ---------- Antrag (Modus „Prüfung“ = Vorgabe) ----------
t(mrg_mode() === 'approval' && mrg_require_2fa() && mrg_per_account() === 1 && mrg_quota_mb() === 1024 && mrg_rl_per_hour() === 50 && mrg_min_age_days() === 0, 'Vorgaben: Prüfung durch die Verwaltung, 2FA verlangt, 1 Postfach, 1024 MB, 50/h');
t(throws(fn() => mrg_request($L($UB), ['name' => 'bertbox', 'domain' => 'example.org', 'rules' => '1']), '/Zwei-Faktor/'), 'ohne 2FA im Konto: kein Antrag');
$u = $L($UA);
t(throws(fn() => mrg_request($u, ['name' => 'annabox', 'domain' => 'example.org', 'rules' => '']), '/Regeln/') && throws(fn() => mrg_request($u, ['name' => 'annabox', 'domain' => 'evil.org', 'rules' => '1']), '/Domain/')
    && throws(fn() => mrg_request($u, ['name' => 'admin', 'domain' => 'example.org', 'rules' => '1']), '/reserviert/') && throws(fn() => mrg_request($u + ['preview' => 1], ['name' => 'annabox', 'domain' => 'example.org', 'rules' => '1']), '/Ansicht/'), 'Regeln-Häkchen, Domain-Auswahl, reservierter Name, „Ansicht als Rolle“ geprüft');
t(throws(fn() => mrg_request($u, ['name' => 'anna' . $sfx, 'domain' => 'example.org', 'rules' => '1']), '/automatische Adresse/'), 'eigener Benutzername auf der Hauptdomain = schon die automatische Adresse');
$db->prepare("INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (?, ?, 1, ?, ?)")->execute([$UC, 'belegt@example.org', $now, $now]);
t(throws(fn() => mrg_request($u, ['name' => 'belegt', 'domain' => 'example.org', 'rules' => '1']), '/vergeben/'), 'Adresse eines automatischen Postfachs ist belegt');
$r1 = mrg_request($u, ['name' => 'Anna.Box', 'domain' => 'spukpost.de', 'rules' => '1'], $now, $api);
t($r1['status'] === 'offen' && $r1['address'] === 'anna.box@spukpost.de' && (int)$r1['quota_mb'] === 1024 && $r1['slot'] === 'anna.box@spukpost.de' && $writes() === [], 'Antrag auf anna.box@spukpost.de (zweite Domain) → offen, noch KEIN Mailcow-Aufruf');
t(throws(fn() => mrg_request($u, ['name' => 'annazwei', 'domain' => 'example.org', 'rules' => '1']), '/schon/'), 'ein Postfach (bzw. offener Antrag) je Konto');
t(throws(fn() => mrg_request($L($UC), ['name' => 'anna.box', 'domain' => 'spukpost.de', 'rules' => '1']), '/vergeben/') && mrg_request($L($UC), ['name' => 'anna.box', 'domain' => 'example.org', 'rules' => '1'])['status'] === 'offen', 'dieselbe Adresse nie doppelt (andere Domain geht)');
t(mrg_insert($UD, 'slotprobe', 'example.org', 1024, $now) > 0 && mrg_insert($UA, 'slotprobe', 'example.org', 1024, $now) === 0, 'slot UNIQUE: gleicher Treffer nie zweimal (' . $engine . ')');
$db->prepare("UPDATE mailreg_requests SET status = 'storniert', slot = NULL WHERE lpart = 'slotprobe'")->execute();
// Tageslimit
set_setting('mailreg_per_account', '5');
$cnt = 0; $err = '';
for ($i = 0; $i < 8; $i++) try { mrg_request($L($UK), ['name' => 'dirk.box' . $i, 'domain' => 'example.org', 'rules' => '1'], $now); $cnt++; } catch (MrgError $e) { $err = $e->getMessage(); }
t($cnt === MRG_DAILY_MAX && strpos($err, '24 Stunden') !== false, 'höchstens ' . MRG_DAILY_MAX . ' Anträge in 24 Stunden (' . $cnt . ' angenommen, dann gesperrt)');
$db->prepare("UPDATE mailreg_requests SET status = 'storniert', slot = NULL WHERE user_id = ?")->execute([$UK]);
set_setting('mailreg_per_account', '1');

// Mindestalter
set_setting('mailreg_min_age_days', '30');
$db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', $now - 5 * 86400), $AD]);
t(throws(fn() => mrg_request($L($AD), ['name' => 'altersprobe', 'domain' => 'example.org', 'rules' => '1']), '/30 Tage/'), 'Mindestalter des Kontos (30 Tage) greift');
set_setting('mailreg_min_age_days', '0');
// 2FA nicht verlangt
set_setting('mailreg_require_2fa', '0');
$rB = mrg_request($L($UB), ['name' => 'bert.box', 'domain' => 'example.org', 'rules' => '1']);
t($rB['status'] === 'offen', '2FA-Pflicht ausgeschaltet → Antrag auch ohne 2FA');
set_setting('mailreg_require_2fa', '1');
// Konto inaktiv / gebannt
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UD]);
t(throws(fn() => mrg_request($L($UD), ['name' => 'inaktiv1', 'domain' => 'example.org', 'rules' => '1']), '/nicht aktiv/'), 'inaktives Konto: kein Antrag');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$UD]);
$bid = ban_create($L($OWN), ['who' => '#' . $UD, 'reason' => 'Testbann', 'kind' => 'temp', 'preset' => '1h', 'category' => 'spam']);
t(throws(fn() => mrg_request($L($UD), ['name' => 'gebannt1', 'domain' => 'example.org', 'rules' => '1']), '/gesperrt|nicht aktiv/'), 'gebanntes Konto: kein Antrag');
ban_lift($L($OWN), $bid, 'Test');

// ---------- Rechte + Entscheidung ----------
$aId = (int)$r1['id'];
t(throws(fn() => mrg_approve($L($UC), $aId, '', $now, $api), '/Recht/') && throws(fn() => mrg_reject($L($UC), $aId, 'nein', $now), '/Recht/') && throws(fn() => mrg_lock($L($UC), $aId, true, 'x'), '/Recht/') && throws(fn() => mrg_settings_save($L($AD), []), '/Recht/'), 'ohne mail.admin: Genehmigen/Ablehnen/Sperren verweigert; mail.admin ohne system.manage: keine Einstellungen');
t(strpos($audAll(), 'Aktion verweigert') !== false && $writes() === [], 'verweigerte Aktionen stehen im Audit-Log, kein Mailcow-Aufruf');
t(throws(fn() => admin_mrg_post('quatsch', []), '/Unbekannte/') && throws(fn() => admin_mrg_post('mrg_approve', ['id' => $aId], $L($UC)), '/Recht/') && MRG_ADMIN_ACTIONS['mrg_approve'] === 'mail.admin' && MRG_ADMIN_TABS['mailreg'][2] === ['mail.admin'], 'Admin-Aktionen prüfen das Recht im Modul noch einmal; Reiter nur mit mail.admin');
// Selbst-Genehmigung: Verwalter beantragt selbst
$rAd = mrg_request($L($AD), ['name' => 'verwalter.box', 'domain' => 'example.org', 'rules' => '1']);
t(throws(fn() => mrg_approve($L($AD), (int)$rAd['id'], '', $now, $api), '/eigenen Antrag/') && $writes() === [], 'den eigenen Antrag genehmigt niemand selbst');
t(mrg_approve($L($SY), (int)$rAd['id'], '', $now, $api) !== '' && mrg_get((int)$rAd['id'])['status'] === 'aktiv', 'ein anderer mail.admin genehmigt');
$mc['calls'] = [];
// Spukpost: Domain noch nicht in Mailcow → Fehler, wiederholbar
$msg = mrg_approve($L($AD), $aId, 'Willkommen', $now, $api);
$row = mrg_get($aId);
t($row['status'] === 'fehler' && strpos($row['last_err'], 'spukpost.de') !== false && (int)$row['tries'] === 1 && (int)$row['mc_state'] === 0 && strpos($msg, 'Fehler') !== false && !isset($mc['boxes']['anna.box@spukpost.de']), 'Domain spukpost.de noch nicht in Mailcow → Zustand „fehler“, nichts angelegt');
$mc['domains'][] = 'spukpost.de'; $mc['dkim']['spukpost.de'] = 'v=DKIM1;p=XYZ';
t(strpos(mrg_retry($L($AD), $aId, $now + 5, $api), 'Angelegt') === 0 && mrg_get($aId)['status'] === 'aktiv', 'Domain eingerichtet → „Erneut versuchen“ legt das Postfach an');
$bx = $mc['boxes']['anna.box@spukpost.de'] ?? null;
t($bx && $bx['active'] === 1 && $bx['authsource'] === 'mailcow' && $bx['quota'] === 1024 && ($bx['rl'] ?? null) === ['rl_value' => 50, 'rl_frame' => 'h'] && $bx['rl_order'] > $bx['order'] && $bx['on_order'] > $bx['rl_order'], 'Mailcow: angelegt (aus) → Sende-Grenze 50/h → eingeschaltet (in dieser Reihenfolge), Speicher 1024, eigene Anmeldung');
t($bx && strlen($bx['pw']) >= 40 && $mc['bad'] === 0, 'Startpasswort: lang, zufällig; API-Schlüssel + Host in jedem Aufruf');
$w = $writes();
t(!array_filter($w, fn($c) => strpos($c[1], 'delete') !== false) && strpos(json_encode($w), $KEY) === false, 'nie ein delete-Aufruf; API-Schlüssel nie im Aufruf-Inhalt');
$dump = json_encode($db->query('SELECT * FROM mailreg_requests')->fetchAll(PDO::FETCH_ASSOC)) . $audAll() . json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC));
t(strpos($dump, $bx['pw']) === false && strpos($dump, $KEY) === false && strpos($dump, $MPW) === false, 'Startpasswort, API-Schlüssel und Master-Passwort stehen nirgends in Tabelle oder Audit-Log');
t(strpos($audAll(), 'GhostMail-Antrag genehmigt') !== false && strpos($audAll(), 'GhostMail: Postfach angelegt') !== false && strpos($audAll(), 'GhostMail beantragt') !== false, 'Audit: beantragt, genehmigt, angelegt');
// idempotent
t(throws(fn() => mrg_approve($L($AD), $aId, '', $now, $api), '/nicht \(mehr\)/') && throws(fn() => mrg_provision($aId, $api), '/nicht \(mehr\)/'), 'schon aktiv: weder erneut genehmigen noch anlegen');
// Fehler mitten im Anlegen (Sende-Grenze setzen schlägt fehl): Postfach bleibt AUS, Wiederholung legt nicht noch einmal an
$rUC = (int)$one("SELECT id FROM mailreg_requests WHERE user_id = ? AND status = 'offen'", [$UC]);
$mc['fail'] = 'edit/rl-mbox'; $mc['calls'] = [];
mrg_approve($L($AD), $rUC, '', $now, $api);
$row = mrg_get($rUC);
t($row['status'] === 'fehler' && (int)$row['mc_state'] === 1 && ($mc['boxes']['anna.box@example.org']['active'] ?? 9) === 0 && !isset($mc['boxes']['anna.box@example.org']['on_order']), 'Sende-Grenze schlägt fehl → Postfach bleibt AUS (nie ohne Grenze eingeschaltet), Zustand „fehler“');
$mc['fail'] = ''; $mc['calls'] = [];
mrg_retry($L($AD), $rUC, $now + 9, $api);
$w = $writes();
t(mrg_get($rUC)['status'] === 'aktiv' && !array_filter($w, fn($c) => $c[1] === 'add/mailbox') && ($mc['boxes']['anna.box@example.org']['active'] ?? 0) === 1, 'Wiederholung: kein zweites add/mailbox, danach an');
// bereits in Mailcow vorhandene (fremde) Adresse wird nie übernommen
$mc['boxes']['fremd@example.org'] = ['username' => 'fremd@example.org', 'active' => 1, 'pw' => 'x'];
$rD = mrg_request($L($UD), ['name' => 'fremd', 'domain' => 'example.org', 'rules' => '1']);
mrg_approve($L($AD), (int)$rD['id'], '', $now, $api);
t(mrg_get((int)$rD['id'])['status'] === 'fehler' && strpos(mrg_get((int)$rD['id'])['last_err'], 'belegt') !== false && $mc['boxes']['fremd@example.org']['pw'] === 'x', 'Adresse in Mailcow schon belegt (von Hand angelegt) → Fehler, fremdes Postfach unangetastet');
// ---------- Nacharbeit: Fehler-Zustand ablehnen/zurückziehen, Postfach übernehmen ----------
// Übernehmen: nur Besitzerin/RootAdmin, Pflichtbeweis „in Mailcow NACH der Genehmigung angelegt“ (created, ±15 min) + Name, zweistufig bestätigt
$rDid = (int)$rD['id'];
$ex2 = fn(?int $at = null) => mrg_adopt_proof(mrg_get($rDid), $api, $at ?? $now + 5);
$fmt = fn(int $t) => date('Y-m-d H:i:s', $t);
$dAt = (int)mrg_get($rDid)['decided_at'];
$adopt = function (array $who, bool $ok = true, ?string $cr = null) use (&$mc, $rDid, $now, $api) { return mrg_adopt($who, $rDid, $ok, $cr ?? (string)($mc['boxes']['fremd@example.org']['created'] ?? ''), $now + 5, $api); };
t(roles_is_owner($L($OWN)) && mrg_can_adopt($L($OWN)) && !mrg_can_adopt($L($AD)) && !mrg_can_adopt($L($SY)) && !mrg_can_adopt($L($UC)), 'Übernehmen dürfen nur Besitzerin/RootAdmin (nicht mail.admin, nicht system.manage)');
t($ex2() === null && throws(fn() => $adopt($L($OWN)), '/Übernehmen nicht möglich/'), 'Übernehmen: anderer Name in Mailcow → kein Beweis, Aktion verweigert');
$mc['boxes']['fremd@example.org']['name'] = 'Dirk';
t($ex2() === null, 'Übernehmen: Name passt, aber Mailcow liefert keine Anlagezeit → kein Beweis');
$bad = [];
foreach (['', 'gestern', '0000-00-00 00:00:00', '2026-13-40 10:00:00', $fmt($dAt) . '.5', date('Y-m-d\TH:i:s', $dAt), 12345, null] as $v) { $mc['boxes']['fremd@example.org']['created'] = $v; if ($ex2() !== null) $bad[] = var_export($v, true); }
t($bad === [], 'Übernehmen: nicht sicher lesbare Anlagezeit → kein Beweis' . ($bad ? ' – offen: ' . implode(',', $bad) : ''));
$mc['boxes']['fremd@example.org']['created'] = $fmt($dAt - 86400);
t($ex2() === null && throws(fn() => $adopt($L($OWN)), '/nicht nachweislich/') && $mc['boxes']['fremd@example.org']['pw'] === 'x', 'Übernehmen: vor der Genehmigung angelegt (fremdes Postfach) → kein Beweis, Besitzerin wird abgewiesen, Postfach unangetastet');
$mc['boxes']['fremd@example.org']['created'] = $fmt($dAt - 1000);
$x1 = $ex2() === null;
$mc['boxes']['fremd@example.org']['created'] = $fmt($now + 5 + 3600);
$x2 = $ex2() === null;
$mc['boxes']['fremd@example.org']['created'] = $fmt($dAt - 600);
t($x1 && $x2 && $ex2() !== null, 'Übernehmen: höchstens 15 Minuten vor der Genehmigung, nie in der Zukunft');
$mc['boxes']['fremd@example.org']['created'] = $fmt($dAt + 2);
t($ex2() !== null && throws(fn() => $adopt($L($AD)), '/Recht/') && throws(fn() => $adopt($L($SY)), '/Recht/') && throws(fn() => $adopt($L($UC)), '/Recht/') && $mc['boxes']['fremd@example.org']['pw'] === 'x', 'Übernehmen: Beweis da, aber mail.admin/system.manage → verweigert');
$db->prepare('UPDATE mailreg_requests SET decided_by = -1 WHERE id = ?')->execute([$rDid]);
t($ex2() === null, 'Übernehmen: automatisch entschiedener Antrag (keine Person genehmigt) → kein Beweis');
$db->prepare('UPDATE mailreg_requests SET decided_by = ? WHERE id = ?')->execute([$AD, $rDid]);
$db->prepare("INSERT INTO mailreg_requests (user_id, lpart, dom, address, status, slot, mc_state, created, updated) VALUES (?, 'fremd', 'example.org', 'fremd@example.org', 'storniert', NULL, 1, ?, ?)")->execute([$UC, $now, $now]);
$tmpId = (int)$db->lastInsertId();
t($ex2() === null, 'Übernehmen: ein anderer Antrag hat dieses Postfach schon angelegt → kein Beweis');
$UQ = auth_create('quinn' . $sfx, $PW, $rNone, 'Quinn'); test_2fa_account($UQ);
$db->prepare("UPDATE mailreg_requests SET address = 'altbox@example.org', lpart = 'altbox' WHERE id = ?")->execute([$tmpId]);
t(throws(fn() => mrg_request($L($UQ), ['name' => 'altbox', 'domain' => 'example.org', 'rules' => '1']), '/schon vergeben/'), 'Adresse, deren Postfach ein früherer (zurückgezogener) Antrag schon angelegt hat, bleibt vergeben');
$db->prepare('DELETE FROM mailreg_requests WHERE id = ?')->execute([$tmpId]);
// Ansicht: Knopf nur für die Besitzerin, Bestätigungsschritt zeigt Adresse, Mailcow-Name, Anlagezeit
test_2fa_login($AD); $_SESSION['auth']['uid'] = $AD; current_user(true);
ob_start(); admin_mrg_view(fn() => [], $rDid, $api); $hvA = (string)ob_get_clean();
test_2fa_login($OWN); $_SESSION['auth']['uid'] = $OWN; current_user(true);
ob_start(); admin_mrg_view(fn() => [], 0, $api); $hvO = (string)ob_get_clean();
ob_start(); admin_mrg_view(fn() => [], $rDid, $api); $hvC = (string)ob_get_clean();
t(strpos($hvA, 'name="adopt"') === false && strpos($hvA, 'mrg_adopt') === false && strpos($hvO, 'name="adopt" value="' . $rDid . '"') !== false && strpos($hvO, 'value="mrg_adopt"') === false, 'Ansicht: „übernehmen …“ nur für die Besitzerin, Schritt 1 ändert nichts (GET)');
t(strpos($hvC, 'value="mrg_adopt"') !== false && strpos($hvC, 'Dirk') !== false && strpos($hvC, $fmt($dAt + 2)) !== false && strpos($hvC, 'fremd@example.org') !== false && strpos($hvC, 'name="confirm"') !== false && strpos($hvC, 'required') !== false, 'Bestätigung: Adresse, Mailcow-Name, Anlagezeit, Pflicht-Häkchen');
t(throws(fn() => $adopt($L($OWN), false), '/bestätigen/') && throws(fn() => $adopt($L($OWN), true, $fmt($dAt + 3)), '/bestätigen/') && $mc['boxes']['fremd@example.org']['pw'] === 'x', 'Übernehmen ohne Bestätigung bzw. mit anderer Anlagezeit → nichts passiert');
$mc['calls'] = [];
$mm = $adopt($L($OWN));
$bf = $mc['boxes']['fremd@example.org'];
t(mrg_get($rDid)['status'] === 'aktiv' && (int)mrg_get($rDid)['mc_state'] === 1 && $bf['pw'] !== 'x' && strlen($bf['pw']) >= 40 && $bf['active'] === 1 && ($bf['rl'] ?? null) === ['rl_value' => 50, 'rl_frame' => 'h'] && strpos($audAll(), 'vorhandenes Postfach übernommen') !== false && strpos($mm, 'Übernommen') === 0, 'Übernehmen (Besitzerin, bestätigt): altes Passwort ersetzt, Grenze gesetzt, eingeschaltet, Audit');
t(!array_filter($mc['calls'], fn($c) => $c[1] === 'add/mailbox') && throws(fn() => $adopt($L($OWN)), '/nicht \(mehr\)/'), 'Übernehmen legt nichts neu an und geht nur im Fehler-Zustand');
// Fehler-Zustand: Verwaltung lehnt ab, Person zieht zurück – Adresse wird frei
$UM = auth_create('mona' . $sfx, $PW, $rNone, 'Mona'); $UN = auth_create('nils' . $sfx, $PW, $rNone, 'Nils'); test_2fa_account($UM); test_2fa_account($UN);
$rM = mrg_request($L($UM), ['name' => 'mona.post', 'domain' => 'example.org', 'rules' => '1']); $rN = mrg_request($L($UN), ['name' => 'nils.post', 'domain' => 'example.org', 'rules' => '1']);
$mc['fail'] = 'add/mailbox';
mrg_approve($L($AD), (int)$rM['id'], '', $now, $api); mrg_approve($L($AD), (int)$rN['id'], '', $now, $api);
$mc['fail'] = '';
t(mrg_get((int)$rM['id'])['status'] === 'fehler' && mrg_get((int)$rN['id'])['status'] === 'fehler', 'zwei genehmigte Anträge im Zustand „fehler“');
t(throws(fn() => mrg_reject($L($UC), (int)$rM['id'], 'nein', $now), '/Recht/') && throws(fn() => mrg_reject($L($AD), (int)$rM['id'], '', $now), '/Grund/'), 'Ablehnen im Fehler-Zustand: Recht + Grund nötig');
mrg_reject($L($AD), (int)$rM['id'], 'Fehler nicht behebbar', $now);
t(mrg_get((int)$rM['id'])['status'] === 'abgelehnt' && mrg_get((int)$rM['id'])['slot'] === null, 'Verwaltung lehnt „fehler“ ab → abgelehnt, Adresse frei');
t(throws(fn() => mrg_cancel($L($UM), (int)$rN['id']), '/nicht/') && strpos(mrg_cancel($L($UN), (int)$rN['id']), 'zurückgezogen') !== false && mrg_get((int)$rN['id'])['status'] === 'storniert' && mrg_get((int)$rN['id'])['slot'] === null, 'Person zieht „fehler“ zurück (nur die eigene) → Adresse frei');
$UP = auth_create('paul' . $sfx, $PW, $rNone, 'Paul'); test_2fa_account($UP);
$rM2 = mrg_request($L($UP), ['name' => 'mona.post', 'domain' => 'example.org', 'rules' => '1']);
t($rM2['status'] === 'offen', 'freigegebene Adresse ist wieder beantragbar');
mrg_cancel($L($UP), (int)$rM2['id']);
t(str_contains((string)file_get_contents($root . '/inc/admin/mailreg_tab.php'), "\$canAdopt && mrg_adopt_proof(\$r, \$transport) !== null") && MRG_ADMIN_ACTIONS['mrg_adopt'] === 'mail.admin', 'Admin-Ansicht: Knopf „Vorhandenes Postfach übernehmen“ nur mit Beweis und Besitzerin/RootAdmin');

// ---------- Ablehnen, Zurückziehen ----------
$UE = auth_create('eva' . $sfx, $PW, $rNone, 'Eva'); $UF = auth_create('finn' . $sfx, $PW, $rNone, 'Finn'); $UG = auth_create('gina' . $sfx, $PW, $rNone, 'Gina');
foreach ([$UE, $UF, $UG] as $x) test_2fa_account($x);
$rE = mrg_request($L($UE), ['name' => 'eva.post', 'domain' => 'example.org', 'rules' => '1']);
t(throws(fn() => mrg_reject($L($AD), (int)$rE['id'], '  ', $now), '/Grund/') && mrg_get((int)$rE['id'])['status'] === 'offen', 'Ablehnen braucht einen Grund');
mrg_reject($L($AD), (int)$rE['id'], 'Name klingt nach Firma', $now);
$row = mrg_get((int)$rE['id']);
t($row['status'] === 'abgelehnt' && $row['slot'] === null && $row['note'] === 'Name klingt nach Firma' && (int)$row['decided_by'] === $AD && strpos($audAll(), 'GhostMail-Antrag abgelehnt') !== false, 'abgelehnt: Grund gespeichert, Adresse wieder frei, Audit');
$rF = mrg_request($L($UF), ['name' => 'eva.post', 'domain' => 'example.org', 'rules' => '1']);
t($rF['status'] === 'offen', 'abgelehnte Adresse ist für andere wieder frei');
t(throws(fn() => mrg_cancel($L($UE), (int)$rF['id']), '/nicht/') && strpos(mrg_cancel($L($UF), (int)$rF['id']), 'zurückgezogen') !== false && mrg_get((int)$rF['id'])['slot'] === null, 'Antrag zurückziehen: nur der eigene, Adresse wird frei');
t($mc['bad'] === 0, 'bisher kein Aufruf ohne gültigen Schlüssel');

// ---------- Passwort ----------
test_2fa_login($UA);
$boxA = mrg_get($aId);
$setpw = fn(string $a, string $b, ?array $u = null, ?int $id = null) => mrg_set_password($u ?? $L($UA), $id ?? $aId, $a, $b, $now, $api);
$mc['calls'] = [];
t(throws(fn() => $setpw('Lang-Genug-Passwort-1', 'Anderes-Passwort-22'), '/nicht gleich/') && throws(fn() => $setpw('kurz1!', 'kurz1!'), '/mindestens/') && throws(fn() => $setpw('xxxxxxxxxxxxxx', 'xxxxxxxxxxxxxx'), '/einfach/')
    && throws(fn() => $setpw('mein-anna.box-passwort', 'mein-anna.box-passwort'), '/nicht enthalten/') && throws(fn() => $setpw(str_repeat('ab', 70), str_repeat('ab', 70)), '/zu lang/') && $writes() === [], 'Passwort-Regeln (gleich, ≥ 12, nicht zu einfach, ohne Namen/Adresse, ≤ 128) – ohne Mailcow-Aufruf');
t(throws(fn() => $setpw('Lang-Genug-Passwort-1', 'Lang-Genug-Passwort-1', $L($UC)), '/nicht \(mehr\) aktiv/') && $writes() === [], 'fremdes Postfach: kein Passwort setzen');
test_2fa_off();
t(throws(fn() => $setpw('Lang-Genug-Passwort-1', 'Lang-Genug-Passwort-1'), '/Zwei-Faktor/') && $writes() === [], 'Anmeldung ohne 2FA-Beweis: kein Passwort setzen');
test_2fa_session($UA);
$PWNEW = 'Sehr-Geheim-' . bin2hex(random_bytes(6)) . '!';
$m = $setpw($PWNEW, $PWNEW);
t(strpos($m, 'gespeichert') !== false && ($mc['boxes']['anna.box@spukpost.de']['pw'] ?? '') === $PWNEW && (int)mrg_get($aId)['pw_set'] === $now, 'Passwort geht an Mailcow (edit/mailbox) und die Zeile merkt nur „gesetzt am“');
$dump = json_encode($db->query('SELECT * FROM mailreg_requests')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM users')->fetchAll(PDO::FETCH_ASSOC));
t(strpos($dump, $PWNEW) === false && strpos($audAll(), 'Passwort festgelegt') !== false, 'Passwort steht nirgends in Tabelle, Konten oder Audit-Log; Audit-Eintrag ohne Wert');
$mc['fail'] = 'edit/mailbox';
$ex = null; try { $setpw($PWNEW . 'x', $PWNEW . 'x'); } catch (Throwable $e) { $ex = $e; }
t($ex instanceof MrgError && $ex->getPrevious() === null && strpos($ex->getMessage(), $PWNEW) === false && strpos($ex->getMessage(), 'geheim-im-log') === false && strpos($ex->getMessage(), $KEY) === false, 'Mailcow lehnt ab: Meldung ohne Passwort/Geheimnisse, ohne verkettete Ausnahme (kein Stack mit Argumenten)');
$mc['fail'] = '';

// ---------- Sperren / Entsperren / Konto-Stand ----------
$boxName = 'anna.box@spukpost.de';
t(throws(fn() => mrg_lock($L($AD), $aId, true, ''), '/Grund/') && $mc['boxes'][$boxName]['active'] === 1, 'Sperren braucht einen Grund');
mrg_lock($L($AD), $aId, true, 'Spam-Meldung', $now + 20, $api);
t(mrg_get($aId)['status'] === 'gesperrt' && $mc['boxes'][$boxName]['active'] === 0 && mrg_get($aId)['note'] === 'Spam-Meldung', 'gesperrt: Postfach in Mailcow AUS (nicht gelöscht), Grund gespeichert');
t(throws(fn() => $setpw('Lang-Genug-Passwort-1', 'Lang-Genug-Passwort-1'), '/aktiv/'), 'gesperrtes Postfach: kein Passwort setzen');
$tx = mrg_task($now + 30, $api);
t(mrg_get($aId)['status'] === 'gesperrt' && $mc['boxes'][$boxName]['active'] === 0, 'Aufgabe schaltet ein von der Verwaltung gesperrtes Postfach nie wieder ein');
mrg_lock($L($AD), $aId, false, '', $now + 40, $api);
t(mrg_get($aId)['status'] === 'aktiv' && $mc['boxes'][$boxName]['active'] === 1 && strpos($audAll(), 'GhostMail entsperrt') !== false, 'entsperrt → aktiv, Audit');
// Konto gesperrt → ruhend → zurück
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UA]);
$tx = mrg_task($now + 50, $api);
t(mrg_get($aId)['status'] === 'ruhend' && $mc['boxes'][$boxName]['active'] === 0 && strpos($tx, '1 ruhend') !== false, 'Konto inaktiv → Postfach ruhend (in Mailcow aus, nie gelöscht)');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$UA]);
$tx = mrg_task($now + 60, $api);
t(mrg_get($aId)['status'] === 'aktiv' && $mc['boxes'][$boxName]['active'] === 1, 'Konto wieder gültig → Postfach kommt von selbst zurück');
$bid = ban_create($L($OWN), ['who' => '#' . $UA, 'reason' => 'Testbann', 'kind' => 'temp', 'preset' => '1h', 'category' => 'spam']);
mrg_task($now + 70, $api);
t(mrg_get($aId)['status'] === 'ruhend' && $mc['boxes'][$boxName]['active'] === 0, 'Bann → Postfach ruhend');
ban_lift($L($OWN), $bid, 'Test'); mrg_task($now + 80, $api);
t(mrg_get($aId)['status'] === 'aktiv', 'Bann aufgehoben → wieder aktiv');
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$UC]);
mrg_task($now + 90, $api);
t(mrg_get($rUC)['status'] === 'ruhend' && $mc['boxes']['anna.box@example.org']['active'] === 0 && !array_filter($mc['calls'], fn($c) => strpos($c[1], 'delete') !== false), 'gelöschtes Konto → Postfach ruhend, nie gelöscht');
// das eigene gesperrte Postfach entsperrt nicht man selbst (mail.admin), nur jemand anderes
mrg_lock($L($SY), (int)$rAd['id'], true, 'Prüfung', $now + 91, $api);
t(throws(fn() => mrg_lock($L($AD), (int)$rAd['id'], false, '', $now + 92, $api), '/eigene Postfach/') && mrg_get((int)$rAd['id'])['status'] === 'gesperrt' && strpos($audAll(), 'Selbst-Entsperren verweigert') !== false, 'eigenes gesperrtes Postfach: Selbst-Entsperren verweigert (Audit)');
t(strpos(mrg_lock($L($SY), (int)$rAd['id'], false, '', $now + 93, $api), 'Entsperrt') === 0 && mrg_get((int)$rAd['id'])['status'] === 'aktiv', 'ein anderer mail.admin entsperrt');
// genehmigt, aber noch beim Anlegen (decided_by gesetzt, Zustand offen): weder zurückziehen noch ablehnen; unentschieden nie anlegen
$UM = auth_create('mia' . $sfx, $PW, $rNone, 'Mia'); test_2fa_account($UM);
$rM = mrg_request($L($UM), ['name' => 'mia.box', 'domain' => 'example.org', 'rules' => '1'], $now + 94, $api);
t(throws(fn() => mrg_provision((int)$rM['id'], $api, $now + 94), '/nicht entschieden/') && !isset($mc['boxes']['mia.box@example.org']), 'unentschiedener Antrag wird nie angelegt');
$db->prepare('UPDATE mailreg_requests SET decided_by = ? WHERE id = ?')->execute([$AD, (int)$rM['id']]);
t(throws(fn() => mrg_cancel($L($UM), (int)$rM['id'], $now + 95), '/nicht \(mehr\) offen/') && throws(fn() => mrg_reject($L($SY), (int)$rM['id'], 'zu spät', $now + 95), '/nicht \(mehr\) offen/') && mrg_get((int)$rM['id'])['slot'] === 'mia.box@example.org', 'nach der Genehmigung: kein Zurückziehen/Ablehnen mehr (Adresse bleibt belegt)');
$db->prepare('UPDATE mailreg_requests SET updated = ? WHERE id = ?')->execute([$now + 95, (int)$rM['id']]);
mrg_task($now + 300, $api);
t(mrg_get((int)$rM['id'])['status'] === 'offen' && !isset($mc['boxes']['mia.box@example.org']), 'genehmigt, Anlegen abgebrochen: Aufgabe wartet erst 10 Minuten');
mrg_task($now + 800, $api);
t(mrg_get((int)$rM['id'])['status'] === 'aktiv' && ($mc['boxes']['mia.box@example.org']['active'] ?? 0) === 1 && isset($mc['boxes']['mia.box@example.org']['rl']), '… dann holt die Aufgabe das Anlegen nach (Sende-Grenze, an)');
$db->prepare("UPDATE mailreg_requests SET status = 'storniert', slot = NULL WHERE id = ?")->execute([(int)$rM['id']]);

// ---------- Automatik ----------
set_setting('mailreg_mode', 'auto');
$mc['calls'] = [];
$rG = mrg_request($L($UG), ['name' => 'gina.mail', 'domain' => 'example.org', 'rules' => '1'], $now + 100, $api);
t($rG['status'] === 'aktiv' && ($mc['boxes']['gina.mail@example.org']['active'] ?? 0) === 1 && (int)$rG['decided_by'] === -1, 'Modus automatisch: Antrag legt sofort an (kein Prüfer, decided_by = -1)');
// Namenskollision: ein Benutzername, dessen <name>@<Hauptdomain> schon ein GhostMail-Postfach ist, ist für neue Konten gesperrt …
t(auth_username_reserved('gina.mail') && auth_username_reserved('Gina.Mail') && auth_username_reserved('anna.box') && auth_validate('gina.mail', 'Lang-Genug-Passwort-1', 'Lang-Genug-Passwort-1') !== ''
    && !auth_username_reserved('eva.post') && !auth_username_reserved('ganz.frei') && auth_username_reserved('mia.box'), 'Benutzername = belegte GhostMail-Adresse (Hauptdomain, auch schon in Mailcow angelegt) → für neue Konten gesperrt; freie/zurückgezogene Adressen nicht');
// … und der Mailcow-Abgleich übernimmt so ein Postfach nie als automatisches Postfach eines Kontos (auch wenn ein Konto den Namen schon hat)
$UGM = auth_create('gina.mail', $PW, $rNone, 'Gina Doppel');
$des = mcow_desired($now + 101);
t(!isset($des['boxes']['gina.mail@example.org']) && !isset($des['boxes']['anna.box@example.org']) && !in_array('gina.mail@example.org', $des['aliases'], true), 'Abgleich: GhostMail-Adresse wird nie das automatische Postfach eines gleichnamigen Kontos (keine Übernahme, kein Alias darauf)');
$db->prepare('DELETE FROM users WHERE id = ?')->execute([$UGM]);
$mc['fail'] = 'add/mailbox';
$UH = auth_create('hanna' . $sfx, $PW, $rNone, 'Hanna'); test_2fa_account($UH);
$rH = mrg_request($L($UH), ['name' => 'hanna.mail', 'domain' => 'example.org', 'rules' => '1'], $now + 110, $api);
t($rH['status'] === 'fehler' && !isset($mc['boxes']['hanna.mail@example.org']), 'automatisch + Mailcow-Fehler → Zustand „fehler“ (Antrag bleibt)');
$mc['fail'] = '';
$tx = mrg_task($now + 120, $api);
t(mrg_get((int)$rH['id'])['status'] === 'aktiv' && isset($mc['boxes']['hanna.mail@example.org']) && strpos($tx, '1 nachgeholt') !== false, 'Aufgabe wiederholt den Fehler selbst');
set_setting('mailreg_mode', 'approval');
// Fehler im Zustand „approval“ ohne Entscheidung werden von der Aufgabe nicht angefasst
$db->prepare("UPDATE mailreg_requests SET status = 'fehler', tries = 6 WHERE id = ?")->execute([(int)$rH['id']]);
mrg_task($now + 130, $api);
t(mrg_get((int)$rH['id'])['status'] === 'fehler', 'nach 5 Fehlversuchen wiederholt die Aufgabe nicht mehr (Verwaltung → „Erneut versuchen“)');
$db->prepare("UPDATE mailreg_requests SET status = 'aktiv', tries = 0 WHERE id = ?")->execute([(int)$rH['id']]);

// ---------- Einstellungen ----------
$base = ['mode' => 'approval', 'domains' => 'example.org, spukpost.de', 'per_account' => '2', 'quota_mb' => '2048', 'rl_per_hour' => '20', 'min_age_days' => '7', 'require_2fa' => '1', 'enabled' => '1'];
t(throws(fn() => mrg_settings_save($L($AD), $base), '/Recht/') && mrg_per_account() === 1, 'Einstellungen nur Besitzerin/system.manage (mail.admin genügt nicht)');
t(strpos(mrg_settings_save($L($SY), $base), 'Gespeichert') === 0 && mrg_per_account() === 2 && mrg_quota_mb() === 2048 && mrg_rl_per_hour() === 20 && mrg_min_age_days() === 7 && mrg_domains() === ['example.org', 'spukpost.de'] && strpos($audAll(), 'GhostMail-Einstellungen') !== false, 'system.manage speichert (Audit)');
t(throws(fn() => mrg_settings_save($L($SY), ['domains' => 'kaputt'] + $base), '/Ungültige Domain/') && throws(fn() => mrg_settings_save($L($SY), ['domains' => 'post.example.org'] + $base), '/intern/')
    && throws(fn() => mrg_settings_save($L($SY), ['mode' => 'egal'] + $base), '/Modus/') && throws(fn() => mrg_settings_save($L($SY), ['quota_mb' => '5'] + $base), '/Speicher/') && throws(fn() => mrg_settings_save($L($SY), ['per_account' => '9'] + $base), '/Postfächer/')
    && mrg_per_account() === 2, 'Einstellungen werden geprüft (Domain, Modus, Zahlen)');
$base = ['per_account' => '1', 'min_age_days' => '0', 'quota_mb' => '1024', 'rl_per_hour' => '50'] + $base;
mrg_settings_save($L($SY), ['enabled' => ''] + $base);
t(!mrg_enabled() && throws(fn() => mrg_request($L($UF), ['name' => 'finn.neu', 'domain' => 'example.org', 'rules' => '1']), '/nicht verf/'), 'Funktion ausgeschaltet → kein neuer Antrag');
set_setting('mailreg_enabled', '1');

// ---------- Nacharbeit: Namen (Teilstrings), Sende-Grenze, Einstellungsrecht, Passwort-2FA, CSS ----------
$bad = []; foreach (['xxadminxx', 'my-support-x', 'adrnin', 'postmasterx', 'a.b.security', 'myghostnodex', 'no.reply.x', 'bigabusebox', 'ad-min-box', 'adm1nbox'] as $r) if ($ok($r)) $bad[] = $r;
$fine = []; foreach (['groot', 'bigrootx'] as $r) if (!$ok($r)) $fine[] = $r;
t($fine === [], 'root nur als ganzes Wort/Anfang gesperrt, nicht mitten im Namen (rootbeer bleibt als Anfang gesperrt)' . ($fine ? ' – abgelehnt: ' . implode(',', $fine) : ''));
t(!$ok('rootbeer') && !$ok('root'), 'root als ganzes Wort und als Anfang weiter gesperrt');
t($bad === [] && $ok('roo') && $ok('rot') && $ok('annabox') && mrg_variants('adrnin') !== ['adrnin'] && in_array('admin', mrg_variants('adrnin'), true), 'Teamwörter auch mitten im Namen (ab 4 Zeichen), rn → m' . ($bad ? ' – offen: ' . implode(',', $bad) : ''));
$rSysOnly = $mkrole(['system.manage']); $SO = auth_create('sysonly' . $sfx, $PW, $rSysOnly, 'Sysonly'); test_2fa_account($SO);
t(throws(fn() => mrg_settings_save($L($SO), $base), '/Recht/') && throws(fn() => mrg_settings_save($L($AD), $base), '/Recht/') && strpos(mrg_settings_save($L($SY), $base), 'Gespeichert') === 0, 'Einstellungen: nur mail.admin UND system.manage (oder Besitzerin) – eines allein genügt nicht');
t(in_array('rl_applied', db_columns($db, 'mailreg_requests'), true) && in_array('rl_at', db_columns($db, 'mailreg_requests'), true), 'Spalten rl_applied/rl_at vorhanden');
// Sende-Grenze
t(throws(fn() => mrg_settings_save($L($SY), ['rl_per_hour' => '0'] + $base), '/Sende-Grenze/') && throws(fn() => mrg_settings_save($L($SY), ['rl_per_hour' => '1001'] + $base), '/Sende-Grenze/'), 'Sende-Grenze 0 und über 1000 abgelehnt (1 bis 1000)');
set_setting('mailreg_rl_per_hour', '0'); $z = mrg_rl_per_hour(); set_setting('mailreg_rl_per_hour', '-7'); $z2 = mrg_rl_per_hour(); set_setting('mailreg_rl_per_hour', '5000'); $z3 = mrg_rl_per_hour();
t($z === 50 && $z2 === 50 && $z3 === 1000, 'alte Werte ≤ 0 gelten als 50, Obergrenze 1000');
set_setting('mailreg_rl_per_hour', '50');
mrg_task($now + 1000, $api); $mc['calls'] = [];
mrg_settings_save($L($SY), ['rl_per_hour' => '30'] + $base);
$mc['calls'] = [];
$tx = mrg_task($now + 1100, $api);
$w1100 = $writes();
$rlw = array_values(array_filter($w1100, fn($c) => $c[1] === 'edit/rl-mbox'));
$notAkt = array_map('strval', $db->query("SELECT address FROM mailreg_requests WHERE status IN ('ruhend','gesperrt')")->fetchAll(PDO::FETCH_COLUMN));
$rlAddr = array_merge(...array_map(fn($c) => (array)json_decode($c[2], true)['items'], $rlw ?: [['', '', '{"items":[]}']]));
t(count($notAkt) >= 1 && !array_intersect($notAkt, $rlAddr) && !array_filter($w1100, fn($c) => $c[1] === 'edit/mailbox'), 'Nachziehen der Sende-Grenze: nur aktive Postfächer, nie ruhende/gesperrte, schaltet nichts ein (' . count($notAkt) . ' ruhend/gesperrt)');
$nAkt = (int)$one("SELECT COUNT(*) FROM mailreg_requests WHERE status = 'aktiv'");
t(count($rlw) === $nAkt && $nAkt >= 3 && !array_filter($rlw, fn($c) => json_decode($c[2], true)['attr']['rl_value'] !== 30) && (int)$one("SELECT COUNT(*) FROM mailreg_requests WHERE status = 'aktiv' AND rl_applied = 30") === $nAkt && ($mc['boxes']['anna.box@spukpost.de']['rl']['rl_value'] ?? 0) === 30 && strpos($tx, 'Sende-Grenzen') !== false, 'geänderte Sende-Grenze: die Aufgabe setzt sie bei allen aktiven Postfächern einmal neu (' . $nAkt . ')');
$mc['calls'] = []; mrg_task($now + 1200, $api);
t(!array_filter($writes(), fn($c) => $c[1] === 'edit/rl-mbox'), 'danach kein erneutes Setzen innerhalb eines Tages');
mrg_task($now + 1200 + MRG_RL_REFRESH + 5, $api);
t(count(array_filter($writes(), fn($c) => $c[1] === 'edit/rl-mbox')) === $nAkt, 'nach einem Tag wird die Grenze je Postfach einmal neu gesetzt (heilt verlorenen Stand)');
mrg_settings_save($L($SY), ['rl_per_hour' => '50'] + $base);
// Passwort: 2FA-Beweis immer, wenn das Konto 2FA hat – auch bei ausgeschalteter Pflicht
set_setting('mailreg_require_2fa', '0');
test_2fa_login($UA); test_2fa_off();
t(throws(fn() => $setpw('Noch-Ein-Passwort-77!', 'Noch-Ein-Passwort-77!'), '/Zwei-Faktor/'), 'Konto mit 2FA, Anmeldung ohne Beweis: Passwort setzen verweigert, auch wenn „2FA verlangen“ aus ist');
test_2fa_session($UA);
t(strpos($setpw('Noch-Ein-Passwort-77!', 'Noch-Ein-Passwort-77!'), 'gespeichert') !== false, 'mit 2FA-Beweis geht es');
$rB2 = (int)$rB['id'];
mrg_approve($L($AD), $rB2, '', $now + 2000, $api);
t(mrg_get($rB2)['status'] === 'aktiv' && !mrg_has_2fa($L($UB)), 'Konto ohne 2FA (Pflicht aus): Postfach genehmigt');
t(strpos(mrg_set_password($L($UB), $rB2, 'Bert-Neues-Passwort-9!', 'Bert-Neues-Passwort-9!', $now + 2001, $api), 'gespeichert') !== false, 'Konto ohne 2FA und Pflicht aus: Passwort ohne Beweis möglich');
set_setting('mailreg_require_2fa', '1');
t(throws(fn() => mrg_set_password($L($UB), $rB2, 'Bert-Neues-Passwort-9!x', 'Bert-Neues-Passwort-9!x', $now + 2002, $api), '/Zwei-Faktor/'), 'Pflicht wieder an: Konto ohne 2FA kann kein Passwort setzen');
// CSS-Klasse statt Inline-Stil
$tabSrc = (string)file_get_contents($root . '/inc/admin/mailreg_tab.php');
t(strpos($tabSrc, 'min-width:0') === false && strpos($tabSrc, 'mrg-nomin') !== false && str_contains((string)file_get_contents($root . '/assets/css/hud.css'), '.check.mrg-nomin'), 'Häkchen-Zeile: Klasse in hud.css statt style="min-width:0"');
test_2fa_session($UA);

// ---------- Oberflächen ----------
test_2fa_login($SY);
$_SESSION['auth']['uid'] = $SY; current_user(true);
ob_start(); admin_mrg_view(function () { return ['example.org' => ['mailcow' => true, 'active' => true, 'dkim' => true], 'spukpost.de' => ['mailcow' => false, 'active' => false, 'dkim' => null]]; }); $hv = (string)ob_get_clean();
t(strpos($hv, 'anna.box@spukpost.de') !== false && strpos($hv, 'sz-xl') !== false && strpos($hv, 'sz-m') !== false && strpos($hv, 'mrg_settings') !== false && strpos($hv, 'noch nicht in Mailcow') !== false && strpos($hv, 'ghostnode mailcow domain add') !== false, 'Verwaltung: Karten im Raster (sz-*), Postfächer, Einstellungen, Domain-Stand');
t(strpos($hv, $KEY) === false && strpos($hv, $MPW) === false && strpos($hv, $PWNEW) === false && strpos($hv, '<script') === false && strpos($hv, 'onclick') === false, 'Verwaltung: keine Geheimnisse, keine Inline-Skripte');
$rI = mrg_request($L($UF), ['name' => 'finn.offen', 'domain' => 'example.org', 'rules' => '1']);
ob_start(); admin_mrg_view(function () { return []; }); $hv2 = (string)ob_get_clean();
t(strpos($hv2, 'finn.offen@example.org') !== false && strpos($hv2, 'mrg_approve') !== false && strpos($hv2, 'mrg_reject') !== false && strpos($hv2, 'required minlength="3"') !== false, 'offener Antrag: Genehmigen und Ablehnen (Grund Pflicht)');
$hu = mrg_me_html($L($UA)); $hf = mrg_me_html($L($UF));
t(strpos($hu, 'anna.box@spukpost.de') !== false && strpos($hu, 'mail.example.org') !== false && strpos($hu, '993') !== false && strpos($hu, '587') !== false && strpos($hu, 'mrg_password') !== false && strpos($hu, '/SOGo/') !== false && strpos($hu, 'type="password"') !== false, 'Mitglied: Adresse, Webmail, IMAP/SMTP-Angaben, Passwort-Formular');
t(strpos($hu . $hf, $KEY) === false && strpos($hu . $hf, $MPW) === false && strpos($hu, $PWNEW) === false && strpos($hu . $hf, '<script') === false && strpos($hf, 'wird geprüft') !== false && strpos($hf, 'mrg_cancel') !== false, 'Mitglied: keine Geheimnisse/Inline-Skripte; offener Antrag zeigt „wird geprüft“ + Zurückziehen');
$UL = auth_create('lena' . $sfx, $PW, $rNone, 'Lena');
$hn = mrg_me_html($L($UL));
t(strpos($hn, 'Zwei-Faktor') !== false && strpos($hn, 'mrg_request') === false, 'Konto ohne 2FA: Hinweis statt Formular');
$hAnna = mrg_me_html($L($UE));
t(strpos($hAnna, 'mrg_request') !== false && strpos($hAnna, '@spukpost.de') !== false && strpos($hAnna, '@example.org') !== false && strpos($hAnna, 'required') !== false, 'Antragsformular: Domains zur Auswahl (spukpost.de wählbar), Pflichtfelder');
$ex = mrg_export($UA);
t(count($ex) === 1 && $ex[0]['adresse'] === 'anna.box@spukpost.de' && strpos(json_encode($ex), $PWNEW) === false, 'Datenexport: eigene Postfächer ohne Passwort');
t(mrg_tab_visible($L($UA)) && mrg_open_count() >= 1, 'Reiter sichtbar, offene Zahl für das Menü');

// ---------- Einbau + Quelltext ----------
$src = (string)file_get_contents($root . '/inc/modules/mailreg.php') . (string)file_get_contents($root . '/inc/admin/mailreg_tab.php');
t(!preg_match('#(delete|del)/(mailbox|alias|domain)#', $src) && strpos($src, 'password_hash') === false && !preg_match('/error_log\([^;]*(pw|pass)/i', $src), 'Quelltext: kein Lösch-Aufruf, kein Passwort-Hash, kein Passwort im Fehlerprotokoll');
t(!preg_match('/(?<!\$db->)\bexec\(|shell_exec|proc_open|passthru|\bsystem\(/', $src), 'Quelltext: kein Shell-Aufruf (nur die vorhandene lokale Mailcow-API)');
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, 'MRG_ADMIN_ACTIONS') && str_contains($adm, 'admin_mrg_post($act, $_POST)') && str_contains($adm, 'MRG_ADMIN_TABS[$tab]') && str_contains($adm, 'admin_mrg_view()') && str_contains($adm, "inc/admin/mailreg_tab.php"), 'admin.php: Aktionen mit Recht (guard_post), Reiter, Ansicht');
$me = (string)file_get_contents($root . '/me.php');
t(str_contains($me, "case 'mrg_request'") && str_contains($me, "'ghostmail' =>") && str_contains($me, 'mrg_me_html($me, null,') && str_contains($me, 'nw_rate_over(\'mrg|\''), 'me.php: Tab, Aktionen, Ratenbegrenzung');
t(str_contains((string)file_get_contents($root . '/inc/modules/mailcow.php'), 'mrg_task($now)') && in_array('mailreg', ADMIN_NAV_GROUPS['people'][2], true), 'Aufgabe „Mailcow-Abgleich“ ruft mrg_task, Menüpunkt in „Benutzer & Rechte“');
t(!str_contains((string)file_get_contents($root . '/inc/modules/mailcow.php'), 'mailreg_requests'), 'der Mailcow-Abgleich (mcow_sync) kennt die neue Tabelle nicht – fasst diese Postfächer nie an (nur über mrg_held_addresses, um sie auszusparen)');

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($fails ? "✖ $fails von $n Tests fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
