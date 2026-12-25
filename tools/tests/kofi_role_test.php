<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Ko-fi-Mitgliedschaft → Website-Rolle „Supporter“ (inc/modules/kofirole.php, Haken in vip_kofi_handle, Task „kofirole“,
 * Zentrale VIP-Listen → Einstellungen, Mein Bereich → 💖 Ko-fi, Datenschutz). Nur Attrappen: Wegwerf-Ordner, Test-Token,
 * erfundene Adressen (example.invalid) – kein echtes Ko-fi, keine echten Konten.
 *   php tools/tests/kofi_role_test.php             (SQLite)
 *   php my.php tools/tests/kofi_role_test.php      (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnkofirole-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
putenv('GN_KOFI_TOKEN');
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/core/tasks.php';
require_once __DIR__ . '/../../inc/admin/server_tab.php';
require_once __DIR__ . '/../../inc/admin/vip_tab.php';
require_once __DIR__ . '/../../inc/modules/kofirole.php';
require_once __DIR__ . '/../../inc/modules/newsletter.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$GLOBALS['__vip_no_autosync'] = true;
foreach (['discord_nsfw_off' => '', 'kofi_role_on' => '1', 'kofi_role_tier' => 'Supporter', 'vip_kofi_types' => implode(',', VIP_KOFI_TYPES), 'vip_kofi_review' => '0'] as $k => $v) set_setting($k, $v);
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$sup = kr_role();
$rid = (int)$sup['id'];
$has = fn(int $uid) => kr_has_role($uid, $rid);
$sfx = bin2hex(random_bytes(3));
$now = time();

// ---------- Konten ----------
$PW = 'Test-Passwort-123!';
$mem = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied'");
$owner = auth_create('besitzerin' . $sfx, $PW, 1, 'Besitzerin');
$adm2 = auth_create('admin' . $sfx, $PW, 1, 'Admin');
$U = [];
foreach (['http', 'panel', 'code', 'mail', 'unbest', 'doppelt', 'doppelt2', 'name', 'hand', 'panik', 'zuordnen', 'su', 'vipmgr', 'rechte'] as $k) $U[$k] = auth_create($k . $sfx, $PW, $mem, ucfirst($k));
foreach ($U as $id) $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$id, $mem]);
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n@su$sfx\n");
$vipRole = roles_create(user_load($owner), ['name' => 'VIP-Pflege' . $sfx, 'color' => '#7fd4a8']);
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$vipRole, 'vip.manage']);
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$U['vipmgr'], $vipRole]); roles_sync_compat($U['vipmgr']);
$L = fn(int $id) => user_load($id);

// ---------- Schema: Stufe 1 (alter Stand ohne mid) → Stufe 2 additiv ----------
$db->exec("CREATE TABLE IF NOT EXISTS kofi_pending (id INTEGER PRIMARY KEY AUTOINCREMENT, mkey TEXT NOT NULL DEFAULT '', kofi_name TEXT NOT NULL DEFAULT '',
    tier TEXT NOT NULL DEFAULT '', paid INTEGER NOT NULL DEFAULT 0, reason TEXT NOT NULL DEFAULT 'link', user_id INTEGER NOT NULL DEFAULT 0, hint TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'offen', done_by INTEGER NOT NULL DEFAULT 0, done_at INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0)");
$db->exec('CREATE INDEX IF NOT EXISTS idx_kofi_pending_status ON kofi_pending (status, reason)');
$db->exec("CREATE TABLE IF NOT EXISTS kofi_shop (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL DEFAULT 0, kofi_name TEXT NOT NULL DEFAULT '',
    items TEXT NOT NULL DEFAULT '', amount TEXT NOT NULL DEFAULT '', currency TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0)");
$db->exec("INSERT INTO kofi_pending (kofi_name, created) VALUES ('Alt A', 1)"); $db->exec("INSERT INTO kofi_pending (kofi_name, created) VALUES ('Alt B', 1)");
set_setting('kofirole_schema', '1');
kr_schema();
$dupMid = false; try { $db->exec("INSERT INTO kofi_shop (mid) VALUES ('x" . $sfx . "')"); $db->exec("INSERT INTO kofi_shop (mid) VALUES ('x" . $sfx . "')"); } catch (Throwable $e) { $dupMid = true; }
t(in_array('mid', db_columns($db, 'kofi_pending'), true) && in_array('mid', db_columns($db, 'kofi_shop'), true) && (int)$one('SELECT COUNT(*) FROM kofi_pending WHERE mid IS NULL') === 2 && $dupMid,
  'M4: Stufe 2 ergänzt mid (eindeutig) an kofi_pending/kofi_shop – Altbestand bleibt (NULL), doppelter mid abgelehnt (' . $engine . ')');
$db->exec("DELETE FROM kofi_pending"); $db->exec("DELETE FROM kofi_shop");

// ---------- Schema, Registrierung ----------
kr_schema();
t(!array_diff(['kofi_codes', 'kofi_members', 'kofi_pending', 'kofi_shop'], db_tables($db)) && setting('kofirole_schema') === KR_SCHEMA, 'Tabellen kofi_codes, kofi_members, kofi_pending, kofi_shop (' . $engine . ')');
t(isset(TASKS['kofirole']) && TASKS['kofirole'][3] === 1440 && TASKS['kofirole'][4] === true, 'täglicher Task „kofirole“ im Aufgabenplaner');
t($sup && $sup['slug'] === 'supporter' && kr_role_why($sup) === '', 'Rolle „Supporter“ (verwaltet, ohne Rechte) darf automatisch vergeben werden');
t(!in_array('Shop Order', VIP_KOFI_TYPES, true) && in_array('vip_kr_assign', VIP_ADMIN_ACTIONS, true) && in_array('vip_kr_dismiss', VIP_ADMIN_ACTIONS, true), 'Shop-Bestellung nicht mehr als VIP-Art; Zuordnen/Verwerfen sind Zentrale-Aktionen (vip.manage + Modulprüfung)');

// ---------- Webhook-Attrappe ----------
$tok = 'kofi-test-' . bin2hex(random_bytes(8));
vip_secret_set('kofi', $tok);
$mk = function (array $over = []) use (&$tok) {
    return json_encode(array_merge(['verification_token' => $tok, 'message_id' => 'm-' . bin2hex(random_bytes(6)), 'timestamp' => gmdate('Y-m-d\TH:i:s\Z'), 'type' => 'Subscription',
        'is_public' => false, 'from_name' => 'Ko Fi', 'message' => '', 'amount' => '5.00', 'email' => 'nobody@example.invalid', 'currency' => 'EUR',
        'is_subscription_payment' => true, 'is_first_subscription_payment' => true, 'kofi_transaction_id' => '00000000-aaaa-bbbb-cccc-' . bin2hex(random_bytes(6)), 'shop_items' => null, 'tier_name' => 'Supporter'], $over));
};
$cntP = fn(string $reason = 'link') => (int)$one("SELECT COUNT(*) FROM kofi_pending WHERE status = 'offen' AND reason = ?", [$reason]);
$M = fn(int $uid) => kr_member($uid);

t(vip_kofi_handle($mk(['verification_token' => 'falsch', 'message' => 'egal']))[0] === 401 && !(int)$one('SELECT COUNT(*) FROM kofi_members') && !$cntP(), 'falsches Token: 401, nichts vergeben, nichts vorgemerkt');

// ---------- (a) Verknüpfungs-Code ----------
$code = kr_code_new($U['code']);
t((bool)preg_match('/^GN-[A-HJKMNP-Z2-9]{4}-[A-HJKMNP-Z2-9]{4}$/', $code), 'Code im Format GN-XXXX-XXXX (ohne 0/O/1/I/L): ' . $code);
$dump = json_encode($db->query('SELECT * FROM kofi_codes')->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, $code) && !str_contains($dump, substr($code, 3, 4) . '-' . substr($code, 8)) && (int)$one('SELECT expires FROM kofi_codes WHERE user_id = ?', [$U['code']]) - $now >= 30 * 86400 - 5, 'Code nur als HMAC gespeichert, 30 Tage gültig');
$c2 = kr_code_new($U['code']);
t((int)$one('SELECT COUNT(*) FROM kofi_codes WHERE user_id = ? AND used = 0', [$U['code']]) === 1 && $c2 !== $code, 'neuer Code ersetzt den alten (nur einer gültig)');
$code = $c2;
$paid1 = $now - 20 * 86400;
$m1 = $mk(['message' => 'Hallo! mein code: ' . strtolower($code) . ' danke', 'email' => 'Code-' . $sfx . '@Example.invalid', 'from_name' => 'Kofi Codename', 'timestamp' => gmdate('Y-m-d\TH:i:s\Z', $paid1)]);
$r = vip_kofi_handle($m1);
$m = $M($U['code']);
t($r[0] === 200 && $has($U['code']) && $m && $m['state'] === 'aktiv' && $m['origin'] === 'kofi' && $m['via'] === 'code' && abs((int)$m['expires'] - ($paid1 + 31 * 86400)) < 5, 'Code in der Nachricht (Groß/Klein egal) → Rolle „Supporter“, läuft 31 Tage nach der Zahlung ab');
t(str_contains($r[1], 'Supporter: aktiv') && (int)$one('SELECT used FROM kofi_codes WHERE user_id = ?', [$U['code']]) > 0 && $m['mkey'] !== '' && !str_contains($m['mkey'], '@'), 'Code eingelöst (einmalig), Ko-fi-E-Mail nur als Prüfsumme am Konto gemerkt');
$exp1 = (int)$m['expires'];
t(vip_kofi_handle($m1) === [200, 'Schon verarbeitet.'] && (int)$M($U['code'])['expires'] === $exp1, 'Replay (gleiche message_id) wird abgewiesen – keine zweite Verlängerung');
// derselbe Code noch einmal (andere E-Mail) → nicht zugeordnet
$before = $cntP();
vip_kofi_handle($mk(['message' => $code, 'email' => 'fremd-' . $sfx . '@example.invalid', 'from_name' => 'Fremde Person']));
$p = $db->query("SELECT * FROM kofi_pending ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
t($cntP() === $before + 1 && str_contains($p['hint'], 'ungültig') && (int)$p['user_id'] === 0, 'benutzter Code ein zweites Mal: keine Zuordnung, „wartet auf Verknüpfung“ mit Hinweis');
// Monatszahlung ohne Code, gleiche E-Mail → verlängert
vip_kofi_handle($mk(['email' => 'code-' . $sfx . '@example.invalid', 'is_first_subscription_payment' => false]));
$m = $M($U['code']);
t($m['via'] === 'verknuepft' && abs((int)$m['expires'] - ($now + 31 * 86400)) < 60 && (int)$m['first_paid'] === $paid1, 'nächste Zahlung (ohne Code, gleiche Ko-fi-E-Mail) verlängert auf 31 Tage ab dieser Zahlung');
// ---------- Spenden (Besitzerin 2026-12-12: keine Stufen mehr – Spende ab Mindestbetrag in EUR = 1 Monat Dank-Rolle) ----------
$don = fn(array $o) => $mk(array_merge(['type' => 'Donation', 'tier_name' => null, 'is_subscription_payment' => false, 'is_first_subscription_payment' => false], $o));
$cnt = (int)$one('SELECT COUNT(*) FROM kofi_members');
$cU = kr_code_new($U['name']);
$r = vip_kofi_handle($don(['amount' => '4.99', 'message' => $cU, 'email' => 'name-' . $sfx . '@example.invalid']));
t(str_contains($r[1], 'unter dem Mindestbetrag') && !$has($U['name']) && (int)$one('SELECT COUNT(*) FROM kofi_members') === $cnt && (int)$one('SELECT COUNT(*) FROM kofi_codes WHERE user_id = ? AND used = 0', [$U['name']]) === 1,
  'Spende unter 5,00 €: keine Rolle, nichts am Konto, Code bleibt gültig – nur Dank im Protokoll');
$pBefore = (int)$one("SELECT COUNT(*) FROM kofi_pending WHERE reason = 'unklar'");
$r = vip_kofi_handle($don(['amount' => '50.00', 'currency' => 'USD', 'message' => $cU, 'email' => 'name-' . $sfx . '@example.invalid']));
$pu = $db->query("SELECT * FROM kofi_pending WHERE reason = 'unklar' ORDER BY id DESC")->fetch(PDO::FETCH_ASSOC);
t(str_contains($r[1], 'unklar') && !$has($U['name']) && (int)$one("SELECT COUNT(*) FROM kofi_pending WHERE reason = 'unklar'") === $pBefore + 1 && str_contains((string)$pu['hint'], '50.00 USD') && str_contains((string)$pu['hint'], 'nicht umgerechnet') && (int)$pu['user_id'] === $U['name'],
  'andere Währung (USD): nie umgerechnet, keine Rolle – Eintrag „Betrag unklar“ für die Besitzerin, Konto vorbelegt');
$r2 = vip_kofi_handle($don(['amount' => 'fünf', 'email' => 'x-' . $sfx . '@example.invalid']));
t(str_contains($r2[1], 'unklar') && (int)$one("SELECT COUNT(*) FROM kofi_pending WHERE reason = 'unklar'") === $pBefore + 2, 'unlesbarer Betrag → ebenfalls „unklar“, keine Rolle');
t(throws(fn() => kr_assign($L($U['vipmgr']), (int)$pu['id'], '#' . $U['name']), '/Besitzerin/') && !$has($U['name']), 'unklaren Eintrag zuordnen: nur Besitzerin/RootAdmin');
t(str_contains(kr_assign($L($owner), (int)$pu['id'], '#' . $U['name']), 'Supporter') && $has($U['name']), 'Besitzerin prüft „unklar“ und ordnet zu → Dank-Rolle');
$db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$U['name'], $rid]); $db->prepare('DELETE FROM kofi_members WHERE user_id = ?')->execute([$U['name']]);
$r = vip_kofi_handle($don(['amount' => '5,00', 'message' => kr_code_new($U['name']), 'email' => 'name-' . $sfx . '@example.invalid']));
$mm = $M($U['name']);
t(str_contains($r[1], 'Supporter: aktiv') && $has($U['name']) && abs((int)$mm['expires'] - (time() + 31 * 86400)) < 60 && $mm['tier'] === 'Spende', 'Spende genau 5,00 € (EUR) mit Code → Dank-Rolle für 31 Tage');
$e1 = (int)$mm['expires'];
vip_kofi_handle($don(['amount' => '20.00', 'email' => 'name-' . $sfx . '@example.invalid']));
vip_kofi_handle($don(['amount' => '7.50', 'email' => 'name-' . $sfx . '@example.invalid']));
t(abs((int)$M($U['name'])['expires'] - $e1) < 60, 'mehrere Spenden addieren sich nicht – höchstens 31 Tage ab der letzten Zahlung');
vip_kofi_handle($don(['amount' => '9.00', 'email' => 'name-' . $sfx . '@example.invalid', 'timestamp' => gmdate('Y-m-d\TH:i:s\Z', time() - 10 * 86400)]));
t(abs((int)$M($U['name'])['expires'] - $e1) < 60, 'ältere Spende verkürzt nie');
$db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$U['name'], $rid]); $db->prepare('DELETE FROM kofi_members WHERE user_id = ?')->execute([$U['name']]);
vip_kofi_handle($mk(['tier_name' => 'Gold', 'message' => kr_code_new($U['name'])]));
t($has($U['name']), 'Altfall „Subscription“ (Stufe egal) zählt wie eine Spende ab dem Mindestbetrag');
$db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$U['name'], $rid]); $db->prepare('DELETE FROM kofi_members WHERE user_id = ?')->execute([$U['name']]);
vip_kofi_handle($mk(['type' => 'Commission', 'tier_name' => null, 'message' => kr_code_new($U['name'])]));
t(!$has($U['name']), 'andere Art („Commission“): keine Rolle');
t(!array_diff(roles_user_permissions($U['code']), roles_user_permissions($U['rechte'])) && !in_array('panel.access', role_permissions($rid), true), 'Dank-Rolle trägt kein Recht (kein panel.access)');
// Mindestbetrag einstellbar (nur Besitzerin/RootAdmin)
t(throws(fn() => kr_settings_save($L($U['vipmgr']), ['on' => 1, 'min' => '1,00']), '/Besitzerin/') && kr_min_cents() === 500, 'Mindestbetrag ändern: nur Besitzerin/RootAdmin');
t(throws(fn() => kr_settings_save($L($owner), ['on' => 1, 'min' => '-3']), '/Mindestbetrag/') && throws(fn() => kr_settings_save($L($owner), ['on' => 1, 'min' => '0']), '/Mindestbetrag/'), 'Mindestbetrag: ungültige Eingaben abgelehnt');
kr_settings_save($L($owner), ['on' => 1, 'min' => '10,00 €']);
$r = vip_kofi_handle($don(['amount' => '9.99', 'message' => kr_code_new($U['name']), 'email' => 'name-' . $sfx . '@example.invalid']));
t(kr_min_cents() === 1000 && !$has($U['name']) && str_contains($r[1], 'unter dem Mindestbetrag'), 'Mindestbetrag 10,00 € eingestellt: 9,99 € gibt keine Rolle');
kr_settings_save($L($owner), ['on' => 1, 'min' => '5']);
t(kr_min_cents() === 500, 'Mindestbetrag zurück auf 5,00 €');
$db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$U['name'], $rid]); $db->prepare('DELETE FROM kofi_members WHERE user_id = ?')->execute([$U['name']]);

// ---------- K1: keine Zuordnung über Newsletter-/Konto-E-Mails ----------
$nsub = function (string $mail, int $uid, bool $confirmed) {
    news_db()->prepare('INSERT INTO news_subs (email, user_id, status, created, confirmed) VALUES (?, ?, ?, ?, ?)')->execute([$mail, $uid, $confirmed ? 'active' : 'pending', time() - 3600, $confirmed ? time() - 3000 : 0]);
};
$nsub('mail-' . $sfx . '@example.invalid', $U['mail'], true);
$db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['unbest-' . $sfx . '@example.invalid', $U['unbest']]);
$before = $cntP();
vip_kofi_handle($mk(['email' => 'MAIL-' . $sfx . '@example.invalid']));
vip_kofi_handle($mk(['email' => 'unbest-' . $sfx . '@example.invalid']));
vip_kofi_handle($mk(['email' => 'nix-' . $sfx . '@example.invalid', 'from_name' => 'name' . $sfx, 'message' => 'vrc: name' . $sfx]));
t(!$has($U['mail']) && !$has($U['unbest']) && !$has($U['name']) && $cntP() === $before + 3 && !function_exists('kr_mail_match'),
  'bestätigte Newsletter-E-Mail, Konto-E-Mail und gleicher Name: keine Rolle, „wartet auf Verknüpfung“ (Weg über E-Mail gestrichen)');
vip_kofi_handle($mk(['message' => kr_code_new($U['mail']), 'email' => 'mail-' . $sfx . '@example.invalid']));   // für spätere Prüfungen: per Code

// ---------- P1: fremde Newsletter-Adresse übernehmen (beide Varianten) ----------
$mails = [];
$GLOBALS['__news_mail'] = function ($to, $subject, $body, $headers) use (&$mails) {
    preg_match_all('/\r\n\r\n([A-Za-z0-9+\/=\r\n]+?)--gn/', $body, $mm);
    $mails[] = [$to, implode("\n", array_map(fn($x) => base64_decode(str_replace("\r\n", '', $x)), $mm[1]))]; return true;
};
set_setting('news_guests', '1');
$victim = 'opfer-' . $sfx . '@example.invalid';
$db->prepare("INSERT INTO news_subs (email, user_id, status, salt, confirm_hash, created, confirmed) VALUES (?, 0, 'active', 'x', '', ?, ?)")->execute([$victim, $now - 900, $now - 800]);
news_subscribe($victim, $U['doppelt']);   // Angreifer, angemeldet, ohne Zugriff auf das Postfach
$row = $db->query("SELECT * FROM news_subs WHERE email = " . $db->quote($victim))->fetch(PDO::FETCH_ASSOC);
$lastMail = end($mails);
t((int)$row['user_id'] === 0 && (int)$row['link_uid'] === $U['doppelt'] && $lastMail && $lastMail[0] === $victim && str_contains($lastMail[1], '@doppelt' . $sfx),
  'P1a: bestätigte Gast-Adresse wird NICHT ans Konto gehängt – neue Bestätigungs-Mail an die Adresse (nennt das Konto)');
vip_kofi_handle($mk(['email' => $victim]));
t(!$has($U['doppelt']), 'P1a: Angreifer bekommt keine Ko-fi-Zahlung/Rolle des Opfers');
preg_match('/c=([0-9a-f]{48})/', $lastMail[1], $tm);
t(news_confirm($tm[1] ?? '') && (int)$one('SELECT user_id FROM news_subs WHERE email = ?', [$victim]) === $U['doppelt'] && (int)$one('SELECT link_uid FROM news_subs WHERE email = ?', [$victim]) === 0,
  'erst mit dem Link aus der Mail (Postfach-Besitz) wird verknüpft');
$victim2 = 'opfer2-' . $sfx . '@example.invalid';
$db->prepare("INSERT INTO news_subs (email, user_id, status, salt, confirm_hash, created, confirmed) VALUES (?, ?, 'pending', 'x', 'abc', ?, 0)")->execute([$victim2, $U['unbest'], $now - 1200]);
news_subscribe($victim2, $U['doppelt2']);   // offene Anmeldung eines anderen Kontos übernehmen
t((int)$one('SELECT user_id FROM news_subs WHERE email = ?', [$victim2]) === $U['unbest'] && (int)$one('SELECT link_uid FROM news_subs WHERE email = ?', [$victim2]) === 0
  && (string)$one('SELECT confirm_hash FROM news_subs WHERE email = ?', [$victim2]) === 'abc',
  'P1b: offene Anmeldung eines anderen Kontos wird nicht umgebogen (user_id, Token und link_uid bleiben)');
unset($GLOBALS['__news_mail']);

// ---------- Besitzerin / Admins: nur Vermerk ----------
$audN = (int)$one('SELECT COUNT(*) FROM audit_log');
vip_kofi_handle($mk(['message' => kr_code_new($owner)]));
vip_kofi_handle($mk(['message' => kr_code_new($adm2)]));
$ownerRoles = array_map(fn($x) => (int)$x['id'], roles_user_rows($owner));
vip_kofi_handle($mk(['message' => kr_code_new($U['su'])]));
t(!$has($U['su']) && $M($U['su'])['state'] === 'vermerk' && $M($U['su'])['note'] === 'RootAdmin', 'RootAdmin: nur Vermerk');
t(!$has($owner) && !$has($adm2) && $M($owner)['state'] === 'vermerk' && $M($adm2)['state'] === 'vermerk' && $M($owner)['note'] === 'Besitzerin' && roles_owner_id() === $owner && in_array(1, $ownerRoles, true),
  'Besitzerin und Admin: nur Vermerk, keine Rollenänderung');
$st = roles_managed_state($owner);
t(($st['supporter'] ?? null) !== true, 'Abgleich der verwalteten Rolle zählt einen Vermerk nicht als Supporter');

// ---------- Hand-Rolle bleibt ----------
$db->prepare("UPDATE roles SET kind = 'normal' WHERE id = ?")->execute([$rid]);   // als normale Rolle: von Hand vergeben (Besitzerin)
roles_assign($L($owner), $U['hand'], $rid, ['via' => 'web']);
t($has($U['hand']), 'Besitzerin vergibt „Supporter“ von Hand (Rolle als normale Rolle)');
vip_kofi_handle($mk(['message' => kr_code_new($U['hand'])]));
t($M($U['hand'])['origin'] === 'hand' && $M($U['hand'])['state'] === 'aktiv', 'Ko-fi-Zahlung bei schon vorhandener Rolle: Herkunft „hand“ gemerkt');

// ---------- verwaltete Rolle hält während der Laufzeit ----------
$db->prepare("UPDATE roles SET kind = 'verwaltet' WHERE id = ?")->execute([$rid]);
roles_sync_managed($U['mail']);
t($has($U['mail']), 'Abgleich der verwalteten Rollen (Login/Task „roles“) lässt die aktive Ko-fi-Rolle stehen');

// ---------- Not-Aus ----------
set_setting('discord_nsfw_off', '1');
$r = vip_kofi_handle($mk(['message' => kr_code_new($U['panik']), 'email' => 'panik-' . $sfx . '@example.invalid']));
kr_task();
t(!$has($U['panik']) && $cntP('panik') === 1 && str_contains($r[1], 'vorgemerkt'), 'Not-Aus: keine Rollenvergabe, Zahlung vorgemerkt (auch der Task vergibt nichts)');
set_setting('discord_nsfw_off', '');
$res = kr_task();
t($has($U['panik']) && $cntP('panik') === 0 && $M($U['panik'])['via'] === 'nach Not-Aus' && str_contains($res, '1 vorgemerkt'), 'nach dem Not-Aus: vorgemerkte Zahlung angewendet (' . $res . ')');

// ---------- Rolle mit Rechten: nie ----------
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'users.manage']);
vip_kofi_handle($mk(['message' => kr_code_new($U['rechte'])]));
t(!$has($U['rechte']) && $M($U['rechte'])['state'] === 'vermerk' && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Supporter nur vermerkt' AND level = 'security'") >= 1, 'Rolle mit Rechten wird nie automatisch vergeben (Vermerk + Sicherheits-Protokoll)');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$rid]);
t(KOFI_ROLE_ALLOWED_PERMS === [], 'Positivliste KOFI_ROLE_ALLOWED_PERMS = [] (Ko-fi gibt nur ein Dank-Abzeichen, keine Rechte – Besitzerin 2026-12-12)');
// Entkopplung: ein Recht – auch panel.access (früher der „Gameserver-Vorteil“) – verbietet die automatische Vergabe
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'panel.access']);
t(str_contains(kr_role_why(kr_role()), 'panel.access'), 'Rolle mit „panel.access“ darf NICHT mehr vergeben werden (kein Gameserver-Vorteil für Zahlende)');
$secN0 = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Supporter nur vermerkt' AND level = 'security'");
vip_kofi_handle($mk(['message' => kr_code_new($U['panel']), 'email' => 'panel-' . $sfx . '@example.invalid']));
t(!$has($U['panel']) && $M($U['panel'])['state'] === 'vermerk' && !in_array('panel.access', roles_user_permissions($U['panel']), true)
  && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Supporter nur vermerkt' AND level = 'security'") === $secN0 + 1, 'Ko-fi-Zahlung bei einer Rolle mit panel.access: nur Vermerk (Audit „security“), kein Panel-Recht');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$rid]);
t(kr_role_why(kr_role()) === '', 'Rolle ohne Rechte darf vergeben werden');
$db->prepare('DELETE FROM kofi_members WHERE user_id = ?')->execute([$U['panel']]);
vip_kofi_handle($mk(['message' => kr_code_new($U['panel']), 'email' => 'panel2-' . $sfx . '@example.invalid']));
t($has($U['panel']) && !in_array('panel.access', roles_user_permissions($U['panel']), true) && !array_diff(roles_user_permissions($U['panel']), ['calendar.private', 'community.use', 'ghosttranslate.use', 'media.browse', 'planer.use', 'push.use']),
  'Ko-fi-Supporter bekommt die Rolle – aber kein panel.access und sonst nichts außer den Mitglied-Rechten');
ob_start(); vip_kr_view($L($owner)); $hp = (string)ob_get_clean();
t(str_contains($hp, 'Nur Dank-Abzeichen') && str_contains($hp, 'ohne Gegenleistung') && !str_contains($hp, 'Gameserver-Vorteil aktiv'), 'Zentrale: „Nur Dank-Abzeichen“, freiwilliger Beitrag ohne Gegenleistung');
$secN = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Supporter nur vermerkt' AND level = 'security'");
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'nsfw.view']);
$db->prepare("UPDATE kofi_codes SET used = 1 WHERE user_id = ?")->execute([$U['rechte']]);
$db->prepare('DELETE FROM kofi_members WHERE user_id = ?')->execute([$U['rechte']]);
vip_kofi_handle($mk(['message' => kr_code_new($U['rechte'])]));
t(!$has($U['rechte']) && $M($U['rechte'])['state'] === 'vermerk' && str_contains($M($U['rechte'])['note'], '(nsfw.view)')
  && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Supporter nur vermerkt' AND level = 'security'") === $secN + 1, 'anderes Recht: nie vergeben (Vermerk + Audit „security“)');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$rid, 'nsfw.view']);

// ---------- Shop-Bestellung ----------
$kl = vip_list_save(['title' => 'Ko-fi ' . $sfx, 'slug' => 'kofi-' . $sfx, 'kofi' => 1]);
$vipN = (int)$one('SELECT COUNT(*) FROM vip_entries WHERE list_id = ?', [$kl]);
$r = vip_kofi_handle($mk(['type' => 'Shop Order', 'tier_name' => null, 'is_subscription_payment' => false, 'from_name' => 'Shopper ' . $sfx, 'email' => 'shop-' . $sfx . '@example.invalid',
    'amount' => '12.50', 'shop_items' => [['direct_link_code' => 'abc123', 'variation_name' => 'Sticker Blau', 'quantity' => 2]],
    'shipping' => ['full_name' => 'Max Muster', 'street_address' => 'Geheimweg 7', 'city' => 'Teststadt', 'postal_code' => '12345', 'country' => 'DE', 'telephone' => '+49 000']]));
$shop = $db->query('SELECT * FROM kofi_shop')->fetchAll(PDO::FETCH_ASSOC);
$sj = json_encode($shop);
t($r[0] === 200 && str_starts_with($r[1], 'Shop-Bestellung') && (int)$one('SELECT COUNT(*) FROM vip_entries WHERE list_id = ?', [$kl]) === $vipN, 'Shop-Bestellung landet NICHT in der VIP-Liste');
t(count($shop) === 1 && $shop[0]['items'] === 'Sticker Blau × 2' && $shop[0]['amount'] === '12.50' && !str_contains($sj, 'Geheimweg') && !str_contains($sj, 'Max Muster') && !str_contains($sj, '12345') && !str_contains($sj, '@'),
  'Shop-Liste: Artikel und Betrag, keine Adresse/Name der Lieferung/E-Mail');
t(vip_kofi_status(['c' => 200, 'm' => $r[1]])[0] === 'Shop-Bestellung', 'Protokoll zeigt „Shop-Bestellung“');

// ---------- Zuordnung in der Zentrale (nur Besitzerin/RootAdmin) ----------
vip_kofi_handle($mk(['email' => 'zuord-' . $sfx . '@example.invalid', 'from_name' => 'Zuord Ko']));
$pid = (int)$one("SELECT MAX(id) FROM kofi_pending WHERE status = 'offen' AND reason = 'link'");
$secBefore = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Aktion verweigert' AND level = 'security'");
t(throws(fn() => kr_assign($L($U['vipmgr']), $pid, '@zuordnen' . $sfx), '/Besitzerin und RootAdmin/') && in_array('vip.manage', $L($U['vipmgr'])['permissions'] ?? roles_user_permissions($U['vipmgr']), true),
  'Recht vip.manage allein reicht nicht zum Zuordnen (Rechte-Vergabe)');
$prev = $L($owner) + ['preview' => 1];
t(throws(fn() => kr_assign($prev, $pid, '@zuordnen' . $sfx)) && throws(fn() => kr_assign($L($adm2), $pid, '@zuordnen' . $sfx)) && throws(fn() => kr_dismiss($L($U['vipmgr']), $pid)),
  'nicht in „Ansicht als Rolle“, nicht als normaler Admin, Verwerfen ebenso geschützt');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Aktion verweigert' AND level = 'security'") >= $secBefore + 4, 'verweigerte Versuche landen als „security“ im Protokoll');
t(throws(fn() => kr_assign($L($U['su']), $pid, '@gibtesnicht' . $sfx), '/nicht gefunden/'), 'unbekanntes Konto: Fehler');
$msg = kr_assign($L($U['su']), $pid, '@zuordnen' . $sfx);
t($has($U['zuordnen']) && $M($U['zuordnen'])['via'] === 'zuordnung' && $one('SELECT status FROM kofi_pending WHERE id = ?', [$pid]) === 'erledigt' && str_contains($msg, 'automatisch'), 'RootAdmin ordnet zu → Rolle, Eintrag erledigt');
t(throws(fn() => kr_assign($L($U['su']), $pid, '@zuordnen' . $sfx), '/nicht \(mehr\) offen/'), 'derselbe Eintrag kein zweites Mal');
vip_kofi_handle($mk(['email' => 'ZUORD-' . $sfx . '@example.invalid', 'from_name' => 'Zuord Ko']));
t($M($U['zuordnen'])['via'] === 'verknuepft', 'danach: Zahlungen derselben Ko-fi-E-Mail werden automatisch zugeordnet');
$pid2 = (int)$one("SELECT MAX(id) FROM kofi_pending WHERE status = 'offen' AND reason = 'link'");
t(kr_dismiss($L($owner), $pid2) === 'Eintrag verworfen.' && $one('SELECT status FROM kofi_pending WHERE id = ?', [$pid2]) === 'verworfen', 'Besitzerin verwirft einen Eintrag');
set_setting('discord_nsfw_off', '1');
vip_kofi_handle($mk(['email' => 'spaet-' . $sfx . '@example.invalid']));
$pid3 = (int)$one("SELECT MAX(id) FROM kofi_pending WHERE status = 'offen' AND reason = 'link'");
$txt = kr_assign($L($owner), $pid3, '#' . $U['rechte']);
t(str_contains($txt, 'Not-Aus') && !$has($U['rechte']) && $one('SELECT reason FROM kofi_pending WHERE id = ?', [$pid3]) === 'panik', 'Zuordnen während des Not-Aus: nur vorgemerkt');
set_setting('discord_nsfw_off', '');
$db->prepare('DELETE FROM kofi_pending WHERE id = ?')->execute([$pid3]);

// ---------- CSRF / Herkunft der Zentrale-Formulare ----------
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ORIGIN'] = 'https://evil.test';
$o1 = same_origin_request();
$_SERVER['HTTP_ORIGIN'] = 'https://site.test'; $_POST = ['_csrf' => 'falsch'];
$o2 = same_origin_request();
$_POST = ['_csrf' => csrf_token()];
$o3 = same_origin_request();
$_SERVER['REQUEST_METHOD'] = 'GET'; unset($_SERVER['HTTP_ORIGIN']); $_POST = [];
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(!$o1 && !$o2 && $o3 && str_contains($adm, "array_fill_keys(VIP_ADMIN_ACTIONS, 'vip.manage')") && str_contains($adm, 'guard_post($perm_for[$act] ?? null);') && str_contains($adm, "strpos(\$act, 'vip_') === 0) { \$msg = admin_vip_post("),
  'CSRF: fremde Herkunft und falsches Token abgelehnt, richtiges Token ok; vip_kr_* laufen über guard_post (Recht + CSRF)');

require_once __DIR__ . '/../../inc/modules/pellimits.php';
$pex = plim_export('');
$pu = ((array)$pex['users'])[(string)$U['panel']] ?? null;
t($pu === null, 'Panel-Soll-Stand: Ko-fi-Supporter steht NICHT drin (kein Panel-Recht, kein Gameserver-Vorteil): ' . json_encode($pu));

// ---------- Ablauf nach 31 Tagen ----------
$later = time() + 36 * 86400;
$res = kr_task($later);
t(!$has($U['code']) && $M($U['code'])['state'] === 'abgelaufen' && !$has($U['mail']) && !$has($U['zuordnen']) && !$has($U['panik']), 'nach 31 Tagen ohne Zahlung: Ko-fi-Rolle entzogen (' . $res . ')');
require_once __DIR__ . '/../../inc/modules/pellimits.php';
$pex = plim_export('');
t(!$has($U['panel']) && !isset(((array)$pex['users'])[(string)$U['panel']]),
  'Entzug nach 31 Tagen: Dank-Abzeichen weg, das Konto steht (wie vorher) nicht im Soll-Stand der Panel-Grenzen');
t($has($U['hand']) && $M($U['hand'])['state'] === 'abgelaufen', 'von Hand vergebene Supporter-Rolle bleibt nach dem Ablauf');
t($M($owner)['state'] === 'abgelaufen' && in_array(1, array_map(fn($x) => (int)$x['id'], roles_user_rows($owner)), true) && roles_owner_id() === $owner, 'Besitzerin: Vermerk abgelaufen, Rollen unverändert');
roles_sync_managed($U['code']);
t(!$has($U['code']), 'Abgleich der verwalteten Rollen vergibt die abgelaufene Rolle nicht neu');
$res2 = kr_task($later);
t(!str_contains($res2, 'entzogen') && !str_contains($res2, 'abgelaufen'), 'zweiter Lauf: nichts mehr zu entziehen (' . $res2 . ')');

// ---------- K2: Ko-fi-Token nur Besitzerin/RootAdmin ----------
$tokEnc = setting('vip_kofi_token_enc');
auth_start_session(user_load($U['vipmgr'])); current_user(true);
$k2 = null; try { admin_vip_post('vip_kofi_settings', ['token' => 'selbst-gesetzt', 'list' => 0]); } catch (Throwable $e) { $k2 = $e; }
$k2b = null; try { admin_vip_post('vip_kofi_settings', ['token_clear' => 1, 'list' => 0]); } catch (Throwable $e) { $k2b = $e; }
t($k2 instanceof InvalidArgumentException && $k2b instanceof InvalidArgumentException && setting('vip_kofi_token_enc') === $tokEnc && vip_kofi_handle($mk(['verification_token' => 'selbst-gesetzt', 'message' => kr_code_new($U['vipmgr'])]))[0] === 401 && !$has($U['vipmgr']),
  'K2: vip.manage allein darf den Ko-fi-Token weder setzen noch löschen (abgelehnt, Token unverändert, gefälschte Zustellung 401)');
t(str_contains(admin_vip_post('vip_kofi_settings', ['list' => 0, 'sub_days' => 35]), 'gespeichert') && setting('vip_kofi_token_enc') === $tokEnc, 'K2: übrige Ko-fi-Einstellungen bleiben mit vip.manage möglich');
auth_start_session(user_load($owner)); current_user(true);
$secT = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Ko-fi: Verification Token%' AND level = 'security'");
admin_vip_post('vip_kofi_settings', ['token' => $tok, 'list' => 0]);
t(setting('vip_kofi_token_enc') !== $tokEnc && vip_secret('kofi') === $tok && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Ko-fi: Verification Token%' AND level = 'security'") === $secT + 1,
  'K2: Besitzerin ändert den Token – Audit „security“');
$_SESSION = []; current_user(true);
set_setting('vip_kofi_types', implode(',', VIP_KOFI_TYPES));

// ---------- M3 / P2: Rolle bekommt nachträglich ein verbotenes Recht ----------
$p2 = auth_create('ptwo' . $sfx, $PW, $mem, 'P2'); $p3 = auth_create('pthree' . $sfx, $PW, $mem, 'P3');
vip_kofi_handle($mk(['message' => kr_code_new($p2), 'email' => 'p2-' . $sfx . '@example.invalid']));
vip_kofi_handle($mk(['message' => kr_code_new($p3), 'email' => 'p3-' . $sfx . '@example.invalid']));
t($has($p2) && $has($p3), 'P2: beide per Code Supporter');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'users.manage']);
t(!kr_active($p2) && (roles_managed_state($p2)['supporter'] ?? null) !== true, 'M3: kr_active zählt nicht, solange die Rolle die Positivliste verletzt');
$sv = (int)$one('SELECT session_version FROM users WHERE id = ?', [$p2]);
vip_kofi_handle($mk(['email' => 'p2-' . $sfx . '@example.invalid']));   // Monatszahlung
t(!$has($p2) && $M($p2)['state'] === 'vermerk' && (int)$one('SELECT session_version FROM users WHERE id = ?', [$p2]) === $sv + 1, 'M3: Verlängerung bei verbotenem Recht → Rolle sofort entzogen, Sitzungen erneuert');
$sv3 = (int)$one('SELECT session_version FROM users WHERE id = ?', [$p3]);
$r3 = kr_task();
t(!$has($p3) && $M($p3)['state'] === 'vermerk' && (int)$one('SELECT session_version FROM users WHERE id = ?', [$p3]) === $sv3 + 1 && str_contains($r3, 'entzogen'), 'M3: Task entzieht alle von Ko-fi vergebenen sofort (' . $r3 . ')');
roles_sync_managed($p3);
t(!$has($p3), 'M3: Abgleich der verwalteten Rollen gibt sie nicht zurück');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$rid, 'users.manage']);
kr_task(time() + 80 * 86400);
t(!$has($p2) && !$has($p3) && $M($p2)['state'] === 'abgelaufen', 'M3: nach Ablauf (Vermerk, Herkunft kofi) bleibt nichts zurück');

// ---------- M4 / P3: Fehler → erneute Zustellung ohne Doppel ----------
$pn = (int)$one('SELECT COUNT(*) FROM kofi_pending');
$d3 = $mk(['email' => 'unbekannt-' . $sfx . '@example.invalid']);
vip_kofi_handle($d3);
$db->prepare('DELETE FROM vip_kofi_seen WHERE mid = ?')->execute([hash('sha256', 'kofi|' . json_decode($d3, true)['message_id'])]);
vip_kofi_handle($d3);
$ds = $mk(['type' => 'Shop Order', 'tier_name' => null, 'shop_items' => [['variation_name' => 'Tasse', 'quantity' => 1]]]);
vip_kofi_handle($ds);
$db->prepare('DELETE FROM vip_kofi_seen WHERE mid = ?')->execute([hash('sha256', 'kofi|' . json_decode($ds, true)['message_id'])]);
vip_kofi_handle($ds);
t((int)$one('SELECT COUNT(*) FROM kofi_pending') === $pn + 1 && (int)$one("SELECT COUNT(*) FROM kofi_shop WHERE items = 'Tasse × 1'") === 1, 'M4: erneute Zustellung derselben message_id → kein zweiter „wartet“-/Shop-Eintrag');
// Fehler in kr_handle → seen gelöscht, Ko-fi darf neu zustellen
set_setting('kofi_role_tier', 'Supporter');
$de = $mk(['message' => kr_code_new($p2), 'email' => 'p2e-' . $sfx . '@example.invalid']);
$pfx = db_is_mysql() ? (string)($GLOBALS['__db_cfg']['prefix'] ?? '') : '';   // die MySQL-Übersetzung setzt den Präfix nur beim ersten Tabellennamen
$db->exec('ALTER TABLE kofi_members RENAME TO ' . $pfx . 'kofi_members_x');
$thrown = false; try { vip_kofi_handle($de); } catch (Throwable $e) { $thrown = true; }
$db->exec('ALTER TABLE kofi_members_x RENAME TO ' . $pfx . 'kofi_members');
$seen = (int)$one('SELECT COUNT(*) FROM vip_kofi_seen WHERE mid = ?', [hash('sha256', 'kofi|' . json_decode($de, true)['message_id'])]);
t($thrown && $seen === 0, 'M4: Fehler bei der Rollenvergabe → Zustellung nicht als verarbeitet gemerkt (Ko-fi stellt neu zu)');
$r = vip_kofi_handle($de);
t($r[0] === 200 && $has($p2), 'M4: erneute Zustellung nach dem Fehler vergibt die Rolle');

// ---------- Zeitstempel fehlt / zu alt → Prüfung ----------
$ts1 = auth_create('tsalt' . $sfx, $PW, $mem, 'TS');
$r = vip_kofi_handle($mk(['message' => kr_code_new($ts1), 'email' => 'ts-' . $sfx . '@example.invalid', 'timestamp' => gmdate('Y-m-d\TH:i:s\Z', time() - 60 * 86400)]));
$r2 = vip_kofi_handle($mk(['message' => kr_code_new($ts1), 'email' => 'ts2-' . $sfx . '@example.invalid', 'timestamp' => '']));
$pp = $db->query("SELECT * FROM kofi_pending WHERE reason = 'pruefen' AND status = 'offen' AND user_id = " . (int)$ts1)->fetchAll(PDO::FETCH_ASSOC);
t(!$has($ts1) && str_contains($r[1], 'Prüfung') && str_contains($r2[1], 'Prüfung') && count($pp) === 2, 'Zeitstempel älter als 40 Tage oder fehlend: keine Verlängerung, „zur Prüfung vorgemerkt“');
t(str_contains(kr_assign($L($owner), (int)$pp[0]['id'], '#' . $ts1), 'Supporter') && $has($ts1) && abs((int)$M($ts1)['expires'] - (time() + 31 * 86400)) < 60, 'Besitzerin gibt die geprüfte Zahlung frei (31 Tage ab Freigabe)');

// ---------- roles_sync_managed: Rolle mit Rechten entzogen → Sitzungen erneuert ----------
$db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'panel.access']);
$sx = auth_create('syncx' . $sfx, $PW, $mem, 'SX');
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$sx, $rid]);
$svx = (int)$one('SELECT session_version FROM users WHERE id = ?', [$sx]);
roles_sync_managed($sx);
t(!$has($sx) && (int)$one('SELECT session_version FROM users WHERE id = ?', [$sx]) === $svx + 1, 'Abgleich entzieht verwaltete Rolle mit Recht → Sitzungen erneuert');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$rid]);   // Rolle wieder ohne Rechte (Positivliste leer)


// ---------- Protokoll + Datenschutz ----------
$aud = json_encode($db->query("SELECT action, detail FROM audit_log WHERE action LIKE 'Ko-fi%'")->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
$mem2 = json_encode($db->query('SELECT * FROM kofi_members')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM kofi_pending')->fetchAll(PDO::FETCH_ASSOC));
t(str_contains($aud, 'Supporter-Rolle vergeben') && !str_contains($aud, 'example.invalid') && !str_contains($aud, 'Kofi Codename') && !str_contains($aud, 'Zuord Ko') && !str_contains($aud, $sfx . '@'),
  'Audit-Log: Vergabe protokolliert, ohne E-Mail und ohne Ko-fi-Namen');
t(!str_contains($mem2, 'example.invalid') && !str_contains($mem2, 'mein code') && !str_contains($mem2, '5.00'), 'Mitglieder/Warteliste: keine E-Mail, keine Nachricht, kein Betrag');
$ds = (string)file_get_contents(__DIR__ . '/../../datenschutz.php');
t(str_contains($ds, 'Ko-fi-Spende → Dank-Rolle „Supporter“') && str_contains($ds, '1 Monat Dank-Rolle, ohne Gegenleistung') && str_contains($ds, '31 Tage nach der letzten Spende') && str_contains($ds, 'Betrag und Währung') && str_contains($ds, 'Ko-fi-Shop-Bestellungen'), 'Datenschutz nennt Daten, Zweck und Speicherdauer');

// ---------- Profil ----------
$pf = kr_profile($U['zuordnen']);
$mp = (string)file_get_contents(__DIR__ . '/../../me.php');
t($pf['state'] === 'abgelaufen' && $pf['linked'] && str_contains($mp, "'kofi' => ['💖', 'Ko-fi']") && str_contains($mp, 'in die Ko-fi-Nachricht schreiben') && str_contains($mp, 'Dank-Abzeichen „Supporter“ bis') && str_contains($mp, 'Freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung') && !preg_match('/<script(?![^>]*\bsrc=)/i', $mp),
  'Profil: Reiter „💖 Ko-fi“ mit Code, Anleitung, „Dank-Abzeichen bis …“ und „ohne Gegenleistung“, keine Inline-Skripte');
kr_unlink($U['zuordnen']);
t(!kr_profile($U['zuordnen'])['linked'], 'Verknüpfung lösen entfernt die E-Mail-Prüfsumme');
kr_delete_user($U['code']);
t(!$M($U['code']) && !(int)$one('SELECT COUNT(*) FROM kofi_codes WHERE user_id = ?', [$U['code']]), 'Kontolöschung entfernt die Ko-fi-Daten');

// ---------- Zentrale-Ansicht ----------
$_SESSION = [];
ob_start(); vip_kr_view($L($U['vipmgr'])); $hv = (string)ob_get_clean();
t(str_contains($hv, 'nur die Besitzerin und RootAdmin') && !str_contains($hv, 'Shopper') && !str_contains($hv, 'Ko-fi-Shop') && !str_contains($hv, '@code' . $sfx), 'Zentrale ohne Besitzerin/RootAdmin: keine Ko-fi-Namen, Konten oder Shop-Liste');
ob_start(); vip_kr_view($L($owner)); $html = (string)ob_get_clean();
t(str_contains($html, 'Dank-Abzeichen „Supporter“ über Ko-fi') && str_contains($html, 'Ko-fi-Shop') && !str_contains($html, '<script') && !str_contains($html, 'onsubmit') && !str_contains($html, 'example.invalid'), 'Zentrale: Ko-fi-Bereich ohne Inline-Skripte und ohne E-Mail');

// ---------- echter Weg über kofi.php (eingebauter PHP-Server, wie vip_test) ----------
file_put_contents($tmp . '/cfg.json', json_encode($GLOBALS['__db_cfg'] ?? null));
file_put_contents($tmp . '/router.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . '); require "kofi.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$post = function (string $data) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . '/kofi.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_POSTFIELDS => http_build_query(['data' => $data])]);
    $b = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$c, trim($b)];
};
try {
    $hb = $mk(['message' => kr_code_new($U['http']), 'email' => 'http-' . $sfx . '@example.invalid']);
    [$c1, $b1] = $post($hb);
    [$c2, $b2] = $post($hb);
    [$c3] = $post($mk(['verification_token' => 'nope', 'message' => kr_code_new($U['http'])]));
    $hasHttp = (bool)$one('SELECT 1 FROM user_roles WHERE user_id = ? AND role_id = ?', [$U['http'], $rid]);
    t($c1 === 200 && str_contains($b1, 'Supporter: aktiv') && $hasHttp && $c2 === 200 && str_contains($b2, 'Schon') && $c3 === 401, 'kofi.php über HTTP: Code → Rolle, Wiederholung „Schon verarbeitet“, falsches Token 401');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}

echo "\n" . ($fails ? "✖ $fails von $n fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
