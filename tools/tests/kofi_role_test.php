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
t($r[0] === 200 && $has($U['code']) && $m && $m['state'] === 'aktiv' && $m['origin'] === 'kofi' && $m['via'] === 'code' && abs((int)$m['expires'] - ($paid1 + 35 * 86400)) < 5, 'Code in der Nachricht (Groß/Klein egal) → Rolle „Supporter“, läuft 35 Tage nach der Zahlung ab');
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
t($m['via'] === 'verknuepft' && abs((int)$m['expires'] - ($now + 35 * 86400)) < 60 && (int)$m['first_paid'] === $paid1, 'nächste Monatszahlung (ohne Code, gleiche Ko-fi-E-Mail) verlängert auf 35 Tage ab dieser Zahlung');
// andere Stufe / andere Art → nichts
$cnt = (int)$one('SELECT COUNT(*) FROM kofi_members');
vip_kofi_handle($mk(['tier_name' => 'Gold', 'message' => kr_code_new($U['name'])]));
vip_kofi_handle($mk(['type' => 'Donation', 'tier_name' => null, 'is_subscription_payment' => false, 'email' => 'code-' . $sfx . '@example.invalid']));
t((int)$one('SELECT COUNT(*) FROM kofi_members') === $cnt && !$has($U['name']), 'andere Stufe („Gold“) oder Einzelspende: keine Rolle');
set_setting('kofi_role_tier', 'Nexus Supporter');
vip_kofi_handle($mk(['tier_name' => 'nexus supporter', 'message' => kr_code_new($U['name'])]));
t($has($U['name']), 'Stufenname ist einstellbar (Groß/Klein egal)');
set_setting('kofi_role_tier', 'Supporter');
$db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$U['name'], $rid]); $db->prepare('DELETE FROM kofi_members WHERE user_id = ?')->execute([$U['name']]);

// ---------- (b) E-Mail nur bestätigt und eindeutig ----------
$nsub = function (string $mail, int $uid, bool $confirmed) {
    news_db()->prepare('INSERT INTO news_subs (email, user_id, status, created, confirmed) VALUES (?, ?, ?, ?, ?)')->execute([$mail, $uid, $confirmed ? 'active' : 'pending', time(), $confirmed ? time() : 0]);
};
$nsub('mail-' . $sfx . '@example.invalid', $U['mail'], true);
$nsub('unbest-' . $sfx . '@example.invalid', $U['unbest'], false);
$nsub('doppelt-' . $sfx . '@example.invalid', $U['doppelt'], true);
$db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['Doppelt-' . $sfx . '@example.invalid', $U['doppelt2']]);   // zweites Konto nennt dieselbe Adresse (unbestätigt)
$db->prepare('UPDATE users SET email = ? WHERE id = ?')->execute(['unbest-' . $sfx . '@example.invalid', $U['unbest']]);
vip_kofi_handle($mk(['email' => 'MAIL-' . $sfx . '@example.invalid']));
t($has($U['mail']) && $M($U['mail'])['via'] === 'mail', 'Ko-fi-E-Mail = genau eine bestätigte E-Mail (doppeltes Opt-in) → Rolle');
$before = $cntP();
vip_kofi_handle($mk(['email' => 'unbest-' . $sfx . '@example.invalid']));
vip_kofi_handle($mk(['email' => 'doppelt-' . $sfx . '@example.invalid']));
vip_kofi_handle($mk(['email' => 'nix-' . $sfx . '@example.invalid', 'from_name' => 'name' . $sfx, 'message' => 'vrc: name' . $sfx]));
t(!$has($U['unbest']) && !$has($U['doppelt']) && !$has($U['doppelt2']) && !$has($U['name']) && $cntP() === $before + 3,
  'unbestätigte E-Mail, mehrdeutige E-Mail und gleicher Anzeige-/Benutzername: keine Rolle, „wartet auf Verknüpfung“');

// ---------- Besitzerin / Admins: nur Vermerk ----------
$audN = (int)$one('SELECT COUNT(*) FROM audit_log');
vip_kofi_handle($mk(['message' => kr_code_new($owner)]));
vip_kofi_handle($mk(['message' => kr_code_new($adm2)]));
$ownerRoles = array_map(fn($x) => (int)$x['id'], roles_user_rows($owner));
vip_kofi_handle($mk(['message' => kr_code_new($U['su'])]));
t(!$has($U['su']) && $M($U['su'])['state'] === 'vermerk' && $M($U['su'])['note'] === 'Superuser', 'Superuser: nur Vermerk');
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
t(KOFI_ROLE_ALLOWED_PERMS === ['panel.access'], 'Positivliste KOFI_ROLE_ALLOWED_PERMS = [panel.access]');
// panel.access erlaubt (Gameserver-Vorteil) – zusammen mit einem weiteren Recht wieder verboten
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'panel.access']);
t(kr_role_why(kr_role()) === '', 'Rolle mit nur „panel.access“ darf vergeben werden');
vip_kofi_handle($mk(['message' => kr_code_new($U['panel']), 'email' => 'panel-' . $sfx . '@example.invalid']));
t($has($U['panel']) && in_array('panel.access', roles_user_permissions($U['panel']), true) && !array_diff(roles_user_permissions($U['panel']), ['panel.access', 'calendar.private', 'media.browse']),
  'Ko-fi-Supporter bekommt panel.access – und sonst nichts außer den Mitglied-Rechten');
ob_start(); vip_kr_view(); $hp = (string)ob_get_clean();
t(str_contains($hp, 'Gameserver-Vorteil aktiv') && !str_contains($hp, 'greift nicht'), 'Zentrale: „🎮 Gameserver-Vorteil aktiv“, wenn die Rolle panel.access hat');
$secN = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Supporter nur vermerkt' AND level = 'security'");
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'nsfw.view']);
$db->prepare("UPDATE kofi_codes SET used = 1 WHERE user_id = ?")->execute([$U['rechte']]);
$db->prepare('DELETE FROM kofi_members WHERE user_id = ?')->execute([$U['rechte']]);
vip_kofi_handle($mk(['message' => kr_code_new($U['rechte'])]));
t(!$has($U['rechte']) && $M($U['rechte'])['state'] === 'vermerk' && str_contains($M($U['rechte'])['note'], '(nsfw.view)')
  && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Supporter nur vermerkt' AND level = 'security'") === $secN + 1, 'panel.access + anderes Recht: nie vergeben (Vermerk + Audit „security“)');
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

// ---------- Zuordnung in der Zentrale (nur Besitzerin/Superuser) ----------
vip_kofi_handle($mk(['email' => 'zuord-' . $sfx . '@example.invalid', 'from_name' => 'Zuord Ko']));
$pid = (int)$one("SELECT MAX(id) FROM kofi_pending WHERE status = 'offen' AND reason = 'link'");
$secBefore = (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Aktion verweigert' AND level = 'security'");
t(throws(fn() => kr_assign($L($U['vipmgr']), $pid, '@zuordnen' . $sfx), '/Besitzerin und Superuser/') && in_array('vip.manage', $L($U['vipmgr'])['permissions'] ?? roles_user_permissions($U['vipmgr']), true),
  'Recht vip.manage allein reicht nicht zum Zuordnen (Rechte-Vergabe)');
$prev = $L($owner) + ['preview' => 1];
t(throws(fn() => kr_assign($prev, $pid, '@zuordnen' . $sfx)) && throws(fn() => kr_assign($L($adm2), $pid, '@zuordnen' . $sfx)) && throws(fn() => kr_dismiss($L($U['vipmgr']), $pid)),
  'nicht in „Ansicht als Rolle“, nicht als normaler Admin, Verwerfen ebenso geschützt');
t((int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Ko-fi: Aktion verweigert' AND level = 'security'") >= $secBefore + 4, 'verweigerte Versuche landen als „security“ im Protokoll');
t(throws(fn() => kr_assign($L($U['su']), $pid, '@gibtesnicht' . $sfx), '/nicht gefunden/'), 'unbekanntes Konto: Fehler');
$msg = kr_assign($L($U['su']), $pid, '@zuordnen' . $sfx);
t($has($U['zuordnen']) && $M($U['zuordnen'])['via'] === 'zuordnung' && $one('SELECT status FROM kofi_pending WHERE id = ?', [$pid]) === 'erledigt' && str_contains($msg, 'automatisch'), 'Superuser ordnet zu → Rolle, Eintrag erledigt');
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
t($pu !== null && str_contains(json_encode($pu), 'supporter') && !str_contains(json_encode($pu), '"admin"'), 'Panel-Soll-Stand: Ko-fi-Supporter mit Stufe „supporter“, nicht „admin“: ' . json_encode($pu));

// ---------- Ablauf nach 35 Tagen ----------
$later = time() + 36 * 86400;
$res = kr_task($later);
t(!$has($U['code']) && $M($U['code'])['state'] === 'abgelaufen' && !$has($U['mail']) && !$has($U['zuordnen']) && !$has($U['panik']), 'nach 35 Tagen ohne Zahlung: Ko-fi-Rolle entzogen (' . $res . ')');
require_once __DIR__ . '/../../inc/modules/pellimits.php';
$pex = plim_export('');
t(!$has($U['panel']) && !in_array('panel.access', roles_user_permissions($U['panel']), true) && !isset(((array)$pex['users'])[(string)$U['panel']]),
  'Entzug nach 35 Tagen: panel.access weg, Konto fehlt im Soll-Stand der Panel-Grenzen (gn-pellimits sperrt dann die Server, löscht nie)');
t($has($U['hand']) && $M($U['hand'])['state'] === 'abgelaufen', 'von Hand vergebene Supporter-Rolle bleibt nach dem Ablauf');
t($M($owner)['state'] === 'abgelaufen' && in_array(1, array_map(fn($x) => (int)$x['id'], roles_user_rows($owner)), true) && roles_owner_id() === $owner, 'Besitzerin: Vermerk abgelaufen, Rollen unverändert');
roles_sync_managed($U['code']);
t(!$has($U['code']), 'Abgleich der verwalteten Rollen vergibt die abgelaufene Rolle nicht neu');
$res2 = kr_task($later);
t(!str_contains($res2, 'entzogen') && !str_contains($res2, 'abgelaufen'), 'zweiter Lauf: nichts mehr zu entziehen (' . $res2 . ')');

// ---------- Protokoll + Datenschutz ----------
$aud = json_encode($db->query("SELECT action, detail FROM audit_log WHERE action LIKE 'Ko-fi%'")->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
$mem2 = json_encode($db->query('SELECT * FROM kofi_members')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM kofi_pending')->fetchAll(PDO::FETCH_ASSOC));
t(str_contains($aud, 'Supporter-Rolle vergeben') && !str_contains($aud, 'example.invalid') && !str_contains($aud, 'Kofi Codename') && !str_contains($aud, 'Zuord Ko') && !str_contains($aud, $sfx . '@'),
  'Audit-Log: Vergabe protokolliert, ohne E-Mail und ohne Ko-fi-Namen');
t(!str_contains($mem2, 'example.invalid') && !str_contains($mem2, 'mein code') && !str_contains($mem2, '5.00'), 'Mitglieder/Warteliste: keine E-Mail, keine Nachricht, kein Betrag');
$ds = (string)file_get_contents(__DIR__ . '/../../datenschutz.php');
t(str_contains($ds, 'Ko-fi-Mitgliedschaft → Rolle „Supporter“') && str_contains($ds, '35 Tage nach der letzten Zahlung') && str_contains($ds, 'Ko-fi-Shop-Bestellungen'), 'Datenschutz nennt Daten, Zweck und Speicherdauer');

// ---------- Profil ----------
$pf = kr_profile($U['zuordnen']);
$mp = (string)file_get_contents(__DIR__ . '/../../me.php');
t($pf['state'] === 'abgelaufen' && $pf['linked'] && str_contains($mp, "'kofi' => ['💖', 'Ko-fi']") && str_contains($mp, 'in die Ko-fi-Nachricht schreiben') && str_contains($mp, 'Supporter bis') && !preg_match('/<script(?![^>]*\bsrc=)/i', $mp),
  'Profil: Reiter „💖 Ko-fi“ mit Code, Anleitung und „Supporter bis …“, keine Inline-Skripte');
kr_unlink($U['zuordnen']);
t(!kr_profile($U['zuordnen'])['linked'], 'Verknüpfung lösen entfernt die E-Mail-Prüfsumme');
kr_delete_user($U['code']);
t(!$M($U['code']) && !(int)$one('SELECT COUNT(*) FROM kofi_codes WHERE user_id = ?', [$U['code']]), 'Kontolöschung entfernt die Ko-fi-Daten');

// ---------- Zentrale-Ansicht ----------
$_SESSION = [];
ob_start(); vip_kr_view(); $html = (string)ob_get_clean();
t(str_contains($html, '💖 Supporter-Rolle über Ko-fi') && str_contains($html, '🛒 Ko-fi-Shop') && !str_contains($html, '<script') && !str_contains($html, 'onsubmit') && !str_contains($html, 'example.invalid'), 'Zentrale: Ko-fi-Bereich ohne Inline-Skripte und ohne E-Mail');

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
