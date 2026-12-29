<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: zweite Adresse für alle Konten auf zusätzlichen Domains (inc/modules/mailcow.php Soll-Stand + Abgleich, mailreg.php, inbox.php
 * mail_send, namenssperre.php, Startseite). Nur Attrappen: Mailcow-API im Speicher, erfundene Konten, kein Netz.
 *   php tools/tests/mailzweit_test.php                  (SQLite)
 *   php tools/ci/my.php tools/tests/mailzweit_test.php  (MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmz-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../../inc/modules/mailstart.php';
require __DIR__ . '/../../inc/modules/namenssperre.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$db = site_db(); acc_schema(); mrg_schema();
$now = time(); $PW = 'Test-Passwort-123!';
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };

// ---------- Mailcow als Attrappe ----------
$KEY = 'k-' . bin2hex(random_bytes(16)); $MPW = bin2hex(random_bytes(20));
file_put_contents(MCOW_ENV_FILE, "MCOW_API_URL='http://127.0.0.1:18097'\nMCOW_API_KEY='$KEY'\nMCOW_HOST='mail.example.org'\nMCOW_LIVE='1'\nMCOW_IMAP='127.0.0.1:10993'\nMCOW_SMTP='127.0.0.1:10587'\nMCOW_MASTER_USER='gnmaster01'\nMCOW_MASTER_PASS='$MPW'\n"); mcow_env(true);
set_setting('inbox_domain', 'post.example.org'); set_setting('mail_domain', 'example.org');
$mc = ['domains' => ['zweit.example' => 3], 'boxes' => [], 'aliases' => [], 'id' => 1, 'edits' => []];
$api = function (string $method, string $url, array $headers, ?string $body) use (&$mc) {
    $path = (string)preg_replace('#^.*/api/v1/#', '', $url);
    $in = $body !== null ? json_decode($body, true) : null;
    $ok = fn() => [200, '[{"type":"success","msg":"ok"}]'];
    $no = fn(string $m) => [200, json_encode([['type' => 'danger', 'msg' => [$m]]])];
    if ($method === 'GET') {
        if ($path === 'get/domain/all') { $o = []; foreach ($mc['domains'] as $d => $max) { $cnt = count(array_filter(array_keys($mc['aliases']), fn($a) => str_ends_with($a, '@' . $d))); $o[] = ['domain_name' => $d, 'max_num_aliases_for_domain' => $max, 'aliases_in_domain' => $cnt]; } return [200, json_encode($o)]; }
        if ($path === 'get/mailbox/all') return [200, $mc['boxes'] ? json_encode(array_values($mc['boxes'])) : '{}'];
        if ($path === 'get/alias/all') return [200, $mc['aliases'] ? json_encode(array_values($mc['aliases'])) : '{}'];
        return [200, '{}'];
    }
    if ($path === 'add/mailbox-group' || $path === 'edit/mailbox-group') { $mc['gruppen'][] = $in; return $ok(); }
    if ($path === 'add/domain') { $mc['domains'][$in['domain']] = $in['aliases']; return $ok(); }
    if ($path === 'edit/domain') { $mc['edits'][] = $in; $mc['domains'][$in['items'][0]] = $in['attr']['aliases']; return $ok(); }
    if ($path === 'add/mailbox') { $u = $in['local_part'] . '@' . $in['domain']; if (isset($mc['aliases'][$u])) return $no('is_alias'); if (isset($mc['boxes'][$u])) return $no('object_exists'); $mc['boxes'][$u] = ['username' => $u, 'name' => $in['name'], 'active' => (int)$in['active'], 'authsource' => 'mailcow']; return $ok(); }
    if ($path === 'edit/mailbox') { foreach ($in['items'] as $u) foreach ($in['attr'] as $k => $v) $mc['boxes'][$u][$k] = $v; return $ok(); }
    if ($path === 'edit/rename-mbox') { $o = $in['attr']['old_local_part'] . '@' . $in['attr']['domain']; $w = $in['attr']['new_local_part'] . '@' . $in['attr']['domain'];
        if (!empty($mc['klemmt']) || (int)($mc['boxes'][$o]['active'] ?? 0) === 0 || isset($mc['aliases'][$w]) || isset($mc['boxes'][$w]) || !isset($mc['boxes'][$o])) return $no('mailbox_invalid');
        $mc['boxes'][$w] = ['username' => $w] + $mc['boxes'][$o]; unset($mc['boxes'][$o]);
        foreach ($mc['aliases'] as $a => $r) if ($r['goto'] === $o) $mc['aliases'][$a]['goto'] = $w;
        $mc['aliases'][$o] = ['id' => $mc['id']++, 'address' => $o, 'goto' => $w, 'active' => 1, 'sogo_visible' => 1, 'sender_allowed' => 0, 'private_comment' => "Mailbox was renamed from $o to $w"];
        return $ok(); }
    if ($path === 'delete/alias') { foreach ($mc['aliases'] as $a => $r) if (in_array($r['id'], $in, true)) unset($mc['aliases'][$a]); return $ok(); }
    if ($path === 'add/alias') { $mc['aliases'][$in['address']] = $in + ['id' => $mc['id']++]; return $ok(); }
    if ($path === 'edit/alias') { foreach ($mc['aliases'] as $a => $r) if (in_array($r['id'], $in['items'], true)) foreach ($in['attr'] as $k => $v) $mc['aliases'][$a][$k] = $v; return $ok(); }
    return $ok();
};
$sync = function () use ($api, &$now) { return mcow_sync($api, $now); };

// ---------- Konten ----------
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MZ' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rWeb = $mkrole(['mail.webmail', 'mail.send']); $rNone = $mkrole([]); $rSys = $mkrole(['mail.admin', 'system.manage']); $rAdm = $mkrole(['mail.admin']);
$OWN = auth_create('chefin', $PW, 1, 'Chefin');
$UA = auth_create('anna', $PW, $rWeb, 'Anna'); $UB = auth_create('bert', $PW, $rWeb, 'Bert'); $UC = auth_create('cora', $PW, $rNone, 'Cora'); $UD = auth_create('dirk', $PW, $rWeb, 'Dirk');
$SY = auth_create('sysadm', $PW, $rSys, 'Sys'); $AD = auth_create('nuradm', $PW, $rAdm, 'Adm');
file_put_contents(INBOX_SUPERUSERS_FILE, "# leer\n"); file_put_contents(SV_SUPERUSERS_FILE, "# leer\n");
$L = fn(int $id) => user_load($id);

// ---------- aus = wie bisher ----------
t(mcow_all_domains() === [] && mcow_zweit_for($L($UA)) === [] && mcow_desired($now)['zweit'] === [], 'Einstellung leer: keine zweite Adresse');
t(str_contains(mst_html('zweit.example', 'https://example.org'), 'Konto erstellen') === false, 'Startseite ohne Einstellung: kein „Konto erstellen“');

// ---------- Einstellung ----------
$base = ['mode' => 'approval', 'domains' => 'example.org, zweit.example', 'per_account' => '1', 'quota_mb' => '1024', 'rl_per_hour' => '50', 'min_age_days' => '0', 'enabled' => '1'];
t(throws(fn() => mrg_settings_save($L($AD), $base + ['all_domains' => 'zweit.example'], $api)), 'ohne system.manage: nicht änderbar');
t(throws(fn() => mrg_settings_save($L($SY), ['all_domains' => 'fehlt.example'] + $base, $api), '/nicht in Mailcow/') && mcow_all_domains() === [], 'Domain, die es in Mailcow nicht gibt: abgelehnt');
foreach (['example.org', 'post.example.org', 'kaputt'] as $x) t(throws(fn() => mrg_settings_save($L($SY), ['all_domains' => $x] + $base, $api)), 'abgelehnt als Zusatz-Domain: ' . $x);
mrg_settings_save($L($SY), ['all_domains' => 'Zweit.Example'] + $base, $api);
t(mcow_all_domains() === ['zweit.example'], 'gespeichert');

// ---------- Fremdes, das bleiben muss ----------
$mc['aliases']['cora@zweit.example'] = ['id' => 900, 'address' => 'cora@zweit.example', 'goto' => 'jemand@zweit.example', 'active' => 1, 'private_comment' => ''];
$mc['boxes']['dirk@zweit.example'] = ['username' => 'dirk@zweit.example', 'name' => 'Hand', 'active' => 1];
$mc['aliases']['abuse@zweit.example'] = ['id' => 901, 'address' => 'abuse@zweit.example', 'goto' => 'hand@extern.test', 'active' => 1, 'private_comment' => 'von Hand'];
$fremd = json_encode([$mc['aliases']['cora@zweit.example'], $mc['aliases']['abuse@zweit.example'], $mc['boxes']['dirk@zweit.example']]);

$r = $sync();
$A = 'anna@zweit.example';
t($r['ok'] && ($mc['aliases'][$A]['goto'] ?? '') === 'anna@example.org' && $mc['aliases'][$A]['sender_allowed'] === 1 && $mc['aliases'][$A]['sogo_visible'] === 1 && $mc['aliases'][$A]['private_comment'] === MCOW_MARK,
    'Abgleich: Alias auf das eigene Postfach, darf senden, in SOGo sichtbar ' . implode(';', $r['errors']));
t(!isset($mc['boxes'][$A]) && ($mc['aliases']['bert@zweit.example']['goto'] ?? '') === 'bert@example.org', 'kein zweites Postfach');
t(($mc['aliases']['postmaster@zweit.example']['goto'] ?? '') === 'contact@example.org', 'postmaster@ der zweiten Domain → Admin-Postfach');
t($fremd === json_encode([$mc['aliases']['cora@zweit.example'], $mc['aliases']['abuse@zweit.example'], $mc['boxes']['dirk@zweit.example']]), 'von Hand Angelegtes unverändert');
$kf = array_column(mcow_zweit_konflikte(), 'a');
t(in_array('cora@zweit.example', $kf, true) && in_array('dirk@zweit.example', $kf, true) && !in_array('abuse@zweit.example', $kf, true), 'Konflikte: fremder Alias und fremdes Postfach (Rollen-Adresse nicht)');
t(mcow_zweit_for($L($UC)) === [] && mcow_zweit_for($L($UD)) === [], 'belegte Adresse wird der Person nicht angezeigt');
t($mc['domains']['zweit.example'] >= 20000 && count($mc['edits']) === 1, 'Alias-Grenze angehoben (Vorgabe zu klein)');
t(mcow_zweit_for($L($UA)) === [$A => true] && mcow_login_for($A) === 'anna@example.org', 'bestätigt: als Absender bereit');
$before = json_encode($mc['aliases']); $r = $sync();
t($r['aliases'] === 0 && json_encode($mc['aliases']) === $before && count($mc['edits']) === 1, 'zweiter Lauf ändert nichts');
$UE = auth_create('emil', $PW, $rWeb, 'Emil');
t(mcow_zweit_for($L($UE)) === [$UE ? 'emil@zweit.example' : '' => false], 'neues Konto: Adresse angekündigt, noch nicht bereit');
t(mcow_welcome_url($L($UE), 'dashboard.php') === 'me.php?tab=ghostmail&neu=1', 'nach der Registrierung: Seite mit beiden Adressen');
$sync();
t(($mc['aliases']['emil@zweit.example']['goto'] ?? '') === 'emil@example.org', 'neues Konto beim nächsten Abgleich');
$html = mrg_me_html($L($UA));
t(str_contains($html, 'anna@example.org') && str_contains($html, $A), 'Mein Bereich nennt beide Adressen');

// ---------- Senden ----------
$sent = [];
$tr = function (string $from, array $rc, string $raw) use (&$sent) { $sent[] = [$from, $raw]; return [true, 'ok']; };
$db->prepare("UPDATE users SET created_at = '2020-01-01 00:00:00'")->execute();
mail_send($L($UA), 'x@extern.test', 'Hallo', 'Text', 0, $tr, $now, '', $A);
t(($sent[0][0] ?? '') === $A && str_contains($sent[0][1], '<' . $A . '>'), 'eigene zweite Adresse als Absender');
foreach (['bert@zweit.example', 'anna@fremd.example', 'contact@example.org', 'cora@zweit.example', 'bert@example.org'] as $x) t(throws(fn() => mail_send($L($UA), 'x@extern.test', 'H', 'T', 0, $tr, $now, '', $x), '/Absender|gehört nicht/'), 'fremder Absender abgelehnt: ' . $x);
t(count($sent) === 1 && mail_sent_today($UA, $now) === 1, 'gemeinsame Tagesgrenze, nichts Fremdes gesendet');

// ---------- mailreg umgekehrt, neue Namen ----------
t(mrg_address_taken($A) && mrg_address_taken('emil@zweit.example') && mrg_address_taken('chefin@zweit.example') && !mrg_address_taken('niemand@zweit.example'), 'Antrag: name@zweite-Domain fremder Konten ist vergeben');
t(throws(fn() => mrg_request($L($UB), ['name' => 'anna', 'domain' => 'zweit.example', 'rules' => '1'], $now, $api)), 'Antrag auf fremden Namen abgelehnt');
$db->prepare("INSERT INTO mailreg_requests (user_id, lpart, dom, address, status, slot, rules_ok, created, updated) VALUES (?, 'frida', 'zweit.example', 'frida@zweit.example', 'offen', 'frida@zweit.example', 1, ?, ?)")->execute([$UB, $now, $now]);
t(auth_username_reserved('frida'), 'Name eines offenen Antrags auf der zweiten Domain: für neue Konten gesperrt');
$UF = auth_create('frida', $PW, $rWeb, 'Frida (Bestand)');
$sync();
t(!isset($mc['aliases']['frida@zweit.example']) && in_array('frida@zweit.example', array_column(mcow_zweit_konflikte(), 'a'), true), 'offener Antrag: übersprungen, Konflikt');

// ---------- Sperre ----------
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$UB]); $sync();
t((int)$mc['aliases']['bert@zweit.example']['active'] === 0 && (int)$mc['boxes']['bert@example.org']['active'] === 0, 'gesperrtes Konto: Postfach und zweite Adresse aus');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$UB]); $sync();
t((int)$mc['aliases']['bert@zweit.example']['active'] === 1, 'entsperrt: wieder an');

// ---------- Umbenennung ----------
$db->prepare("UPDATE users SET username = 'annika' WHERE id = ?")->execute([$UA]);
inbox_alias_on_rename($UA, 'anna', 'annika', $now); $sync(); $sync();
t(($mc['aliases']['annika@zweit.example']['goto'] ?? '') === 'annika@example.org' && ($mc['aliases'][$A]['goto'] ?? '') === 'annika@example.org' && $mc['aliases'][$A]['sender_allowed'] === 0
    && $mc['aliases']['annika@zweit.example']['sender_allowed'] === 1, 'umbenannt: neue Adresse, alte empfängt weiter (ohne Senden)');
t(mrg_address_taken($A) && throws(fn() => mail_send($L($UA), 'x@extern.test', 'H', 'T', 0, $tr, $now, '', $A)), 'alte Adresse bleibt vergeben, kein Absender mehr');

// ---------- Einstellung aus → abgeschaltet, nicht gelöscht ----------
$cnt = count($mc['aliases']); set_setting('mailcow_all_domains', ''); $sync();
t(count($mc['aliases']) === $cnt && (int)$mc['aliases']['annika@zweit.example']['active'] === 0 && (int)$mc['aliases']['emil@zweit.example']['active'] === 0 && (int)$mc['aliases']['cora@zweit.example']['active'] === 1
    && (int)$mc['aliases']['abuse@zweit.example']['active'] === 1, 'aus: eigene Aliasse abgeschaltet, fremde bleiben');
t(mcow_login_for('annika@zweit.example') === 'annika@zweit.example' && mcow_zweit_for($L($UA)) === [], 'aus: kein Absender mehr');
set_setting('mailcow_all_domains', 'zweit.example'); $sync();
t((int)$mc['aliases']['annika@zweit.example']['active'] === 1, 'wieder an');

// ---------- Kontolöschung ----------
require_once __DIR__ . '/../../inc/modules/konto_dienste.php';
$vor = array_column(kdl_vorschau($UE), 'adressen', 'name')['GhostMail'] ?? [];
t(in_array('emil@example.org', $vor, true) && in_array('emil@zweit.example', $vor, true), 'Lösch-Seite nennt beide Adressen');
ns_konto_sperren($UE);
$db->prepare('DELETE FROM mailcow_zweit WHERE user_id = ?')->execute([$UE]); $db->prepare('DELETE FROM users WHERE id = ?')->execute([$UE]);
t(ns_adresse_gesperrt('emil@zweit.example') && mrg_address_taken('emil@zweit.example') && auth_username_sperrfrist('emil'), 'gelöscht: Adresse und Name gesperrt');
$sync();
t((int)$mc['aliases']['emil@zweit.example']['active'] === 0, 'gelöscht: Alias aus');
t(str_contains(file_get_contents(__DIR__ . '/../../inc/modules/konto_loeschen.php'), "'site.mailcow_zweit' => [['u', 'user_id', null]]"), 'Kontolöschung räumt die Zeilen');

// ---------- Startseite, Fehler ----------
set_setting('reg_mode', 'invite');
$html = mst_html('zweit.example', 'https://example.org');
t(!str_contains($html, 'Postfach anlegen') && !str_contains($html, 'Konto erstellen') && str_contains($html, 'name@example.org und name@zweit.example'), 'Startseite, Registrierung zu: Hinweis auf beide Adressen, kein Knopf');
set_setting('reg_mode', 'open'); set_setting('reg_role', (string)$mkrole([]));
$html = mst_html('zweit.example', 'https://example.org');
t(str_contains($html, 'href="https://example.org/admin.php?signup=1">Konto erstellen</a>') && !str_contains($html, 'Postfach anlegen'), 'Startseite, Registrierung offen: „Konto erstellen“ statt „Postfach anlegen“');
set_setting('mailcow_all_domains', 'zweit.example,weg.example'); $r = $sync();
t(!$r['ok'] && str_contains(implode(' ', (array)(mcow_last_sync()['msgs'] ?? [])), 'weg.example') && !preg_grep('/@weg\.example$/', array_keys($mc['aliases'])), 'Domain fehlt in Mailcow: sichtbar gemeldet, sonst läuft es weiter');

// ---------- Alter Name nach 90 Tagen bei einer anderen Person: Post geht nie an die frühere ----------
set_setting('mailcow_all_domains', 'zweit.example');
$ren = function (int $id, string $von, string $nach) use ($db, &$now) { $db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute([$nach, $id]); inbox_alias_on_rename($id, $von, $nach, $now); };
$ziel = function (string $a) use (&$mc) { return isset($mc['boxes'][$a]) ? 'Postfach' : (isset($mc['aliases'][$a]) && (int)$mc['aliases'][$a]['active'] === 1 ? $mc['aliases'][$a]['goto'] : 'aus'); };
$P1 = auth_create('greta', $PW, $rWeb, 'Greta'); $sync(); $mc['boxes']['greta@example.org']['inhalt'] = 'Post von Greta';
$ren($P1, 'greta', 'gretel'); $sync();
t($ziel('greta@example.org') === 'gretel@example.org' && $mc['aliases']['greta@example.org']['private_comment'] === MCOW_MARK, 'umbenannt: von Mailcow angelegte Weiterleitung wird übernommen');
$P2 = auth_create('greta', $PW, $rWeb, 'Andere Greta'); $sync();
t(mcow_zweit_for($L($P2), $now) === [] && $ziel('greta@zweit.example') === 'gretel@example.org', 'in der Frist: alte Adresse bleibt bei der früheren Person, die neue sieht sie nicht als eigene');
$now += 91 * 86400; $mc['klemmt'] = false; $r = $sync();
t($ziel('greta@example.org') === 'Postfach' && !isset($mc['boxes']['greta@example.org']['inhalt']) && $ziel('greta@zweit.example') === 'greta@example.org' && (string)$one('SELECT address FROM mailcow_box WHERE user_id = ?', [$P2]) === 'greta@example.org'
    && ($mc['boxes']['gretel@example.org']['inhalt'] ?? '') === 'Post von Greta', 'nach der Frist: neues, leeres Postfach und beide Adressen für die neue Person ' . implode(';', $r['errors']));
t(mcow_zweit_for($L($P2), $now) === ['greta@zweit.example' => true] && !str_contains(json_encode(mcow_zweit_for($L($P1), $now)), 'greta@'), 'Anzeige und Absender: nur noch die neue Person');
// Ziel-Postfach lässt sich nicht anlegen (von Hand vergebene Weiterleitung): die zweite Adresse wird still, statt bei der früheren Person zu landen
$P3 = auth_create('henri', $PW, $rWeb, 'Henri'); $sync(); $ren($P3, 'henri', 'henrik'); $sync();
$mc['aliases']['henri@example.org']['private_comment'] = 'von Hand übernommen';
$P4 = auth_create('henri', $PW, $rWeb, 'Anderer Henri'); $now += 91 * 86400; $r = $sync();
t(!$r['ok'] && $ziel('henri@zweit.example') === 'aus' && isset($mc['aliases']['henri@example.org']) && (int)$mc['aliases']['henri@example.org']['active'] === 1, 'Postfach nicht anlegbar: zweite Adresse aus, von Hand Angelegtes bleibt und wird gemeldet');
unset($mc['aliases']['henri@example.org']); $sync();
t($ziel('henri@example.org') === 'Postfach' && $ziel('henri@zweit.example') === 'henri@example.org', 'danach von selbst nachgeholt');
// hin und zurück umbenannt; Umbenennung hängt
$P5 = auth_create('jule', $PW, $rWeb, 'Jule'); $sync(); $mc['boxes']['jule@example.org']['inhalt'] = 'Post von Jule';
$ren($P5, 'jule', 'julia'); $sync(); $ren($P5, 'julia', 'jule'); $r = $sync();
t($r['ok'] && ($mc['boxes']['jule@example.org']['inhalt'] ?? '') === 'Post von Jule' && !isset($mc['boxes']['julia@example.org']) && $ziel('julia@example.org') === 'jule@example.org', 'zurück zum alten Namen: Postfach wandert mit ' . implode(';', $r['errors']));
$ren($P5, 'jule', 'juna'); $mc['klemmt'] = true; $sync();
t($ziel('jule@zweit.example') === 'jule@example.org' && isset($mc['boxes']['jule@example.org']), 'Umbenennung hängt: die eigene Post kommt weiter an');
$mc['klemmt'] = false; $sync();
t(($mc['boxes']['juna@example.org']['inhalt'] ?? '') === 'Post von Jule' && $ziel('jule@zweit.example') === 'juna@example.org' && $ziel('juna@zweit.example') === 'juna@example.org', 'nachgeholt');
// Neuer Name ohne eigene Adresse: Postfach behält seinen Namen und bleibt bei der Person
$P7 = auth_create('jorg', $PW, $rWeb, 'Jorg'); $sync(); $mc['boxes']['jorg@example.org']['inhalt'] = 'Post von Jorg';
$ren($P7, 'jorg', 'jürg'); $sync(); $u7 = 'u' . $P7 . '@post.example.org';
t(mcow_box($P7)['address'] === 'jorg@example.org' && !isset($mc['boxes'][$u7]) && $ziel($u7) === 'jorg@example.org' && (int)$mc['aliases'][$u7]['sender_allowed'] === 1 && mcow_login_for($u7) === 'jorg@example.org',
    'Name mit Umlaut: Postfach bleibt, angezeigte Adresse empfängt und sendet');
$now += 91 * 86400; $sync(); $P8 = auth_create('jorg', $PW, $rWeb, 'Anderer Jorg'); $sync(); $sync();
t(mcow_box($P7)['address'] === 'jorg@example.org' && (mcow_box($P8)['address'] ?? '') !== 'jorg@example.org' && ($mc['boxes']['jorg@example.org']['inhalt'] ?? '') === 'Post von Jorg', 'neues Konto mit dem alten Namen bekommt das Postfach nie');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$P7]); $sync();
t((int)$mc['boxes']['jorg@example.org']['active'] === 0, 'Sperre schaltet genau dieses Postfach aus');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$P7]); $ren($P7, 'jürg', 'joerg'); $sync(); $sync();
t(($mc['boxes']['joerg@example.org']['inhalt'] ?? '') === 'Post von Jorg' && (int)$mc['boxes']['joerg@example.org']['active'] === 1 && ($mc['boxes']['jorg@example.org']['inhalt'] ?? '') === ''
    && $ziel('jorg@example.org') !== 'joerg@example.org', 'später wieder mit Adresse (und gerade entsperrt): Postfach wandert mit, der alte Name gehört der neuen Person');
$sync(); t($ziel('jorg@example.org') === 'Postfach' && (mcow_box($P8)['address'] ?? '') === 'jorg@example.org', 'neues Konto hat danach sein eigenes');
// Umbenenn-Weiterleitung von früher, Frist längst vorbei
$P9 = auth_create('dora', $PW, $rWeb, 'Dora'); $sync();
$mc['aliases']['doro@example.org'] = ['id' => $mc['id']++, 'address' => 'doro@example.org', 'goto' => 'dora@example.org', 'active' => 1, 'private_comment' => 'Mailbox was renamed from doro@example.org to dora@example.org'];
$mc['aliases']['dodo@example.org'] = ['id' => $mc['id']++, 'address' => 'dodo@example.org', 'goto' => 'dora@example.org', 'active' => 1, 'private_comment' => 'von Hand'];
$sync(); t($ziel('doro@example.org') === 'aus' && $ziel('dodo@example.org') === 'dora@example.org', 'abgelaufene Umbenenn-Weiterleitung aus, von Hand Angelegtes bleibt');
$PA = auth_create('doro', $PW, $rWeb, 'Doro'); $sync(); t($ziel('doro@example.org') === 'Postfach' && mcow_box($PA)['address'] === 'doro@example.org', 'der Name ist wieder frei');
// Von Hand angelegtes Postfach auf der Hauptdomain
$mc['boxes']['paul@example.org'] = ['username' => 'paul@example.org', 'name' => 'Hand', 'active' => 1, 'inhalt' => 'fremd'];
$PB = auth_create('paul', $PW, $rWeb, 'Paul'); $r = $sync();
t(!$r['ok'] && str_contains(implode(' ', $r['errors']), 'paul@example.org') && !mcow_box($PB) && $mc['boxes']['paul@example.org']['name'] === 'Hand', 'von Hand angelegtes Postfach: gemeldet, nie übernommen');
t(!array_filter($mc['aliases'], fn($x) => $x['goto'] === 'paul@example.org' && (int)$x['active'] === 1), 'keine Weiterleitung auf das fremde Postfach');
// … auch nicht für ein Konto, das schon ein Postfach hat und sich so umbenennt
$PC = auth_create('rolf', $PW, $rWeb, 'Rolf'); $sync(); $mc['boxes']['rolf@example.org']['inhalt'] = 'Post von Rolf';
$mc['boxes']['ralf@example.org'] = ['username' => 'ralf@example.org', 'name' => 'Hand', 'active' => 1, 'inhalt' => 'fremd']; $ren($PC, 'rolf', 'ralf'); $sync(); $sync();
t(mcow_box($PC)['address'] === 'rolf@example.org' && ($mc['boxes']['rolf@example.org']['inhalt'] ?? '') === 'Post von Rolf' && !array_filter($mc['aliases'], fn($x) => $x['goto'] === 'ralf@example.org' && (int)$x['active'] === 1), 'Umbenennung auf ein fremdes Postfach: eigenes bleibt, fremdes nie übernommen');
unset($mc['boxes']['ralf@example.org']); $sync();
t(mcow_box($PC)['address'] === 'ralf@example.org' && ($mc['boxes']['ralf@example.org']['inhalt'] ?? '') === 'Post von Rolf' && setting('mailcow_anlage', '') === '', 'Name frei: Umbenennung wird nachgeholt, kein Merker bleibt');
// Recht mail.admin: das fremde Postfach kommt nie in die Gruppe des Admin-Postfachs
$mc['boxes']['uwe@example.org'] = ['username' => 'uwe@example.org', 'name' => 'Hand', 'active' => 1]; auth_create('uwe', $PW, $rAdm, 'Uwe'); $mc['gruppen'] = []; $sync();
t($mc['gruppen'] !== [] && !str_contains(json_encode($mc['gruppen']), 'uwe@example.org'), 'fremdes Postfach nie in der Gruppe „Admin-Postfach“');
unset($mc['boxes']['uwe@example.org'], $mc['boxes']['paul@example.org']);
// Umbenennung gelang, wurde aber nicht mehr festgehalten
$PD = auth_create('sven', $PW, $rWeb, 'Sven'); $sync(); $ren($PD, 'sven', 'svenja'); $mc['boxes']['svenja@example.org'] = ['username' => 'svenja@example.org'] + $mc['boxes']['sven@example.org']; unset($mc['boxes']['sven@example.org']);
set_setting('mailcow_anlage', json_encode(['svenja@example.org' => $PD])); $sync();
t(mcow_box($PD)['address'] === 'svenja@example.org' && setting('mailcow_anlage', '') === '', 'abgebrochenes Umbenennen wird erkannt');
// Eigenes Postfach angelegt, aber vor dem Festhalten abgebrochen: gehört trotzdem uns
$mc['boxes']['paul@example.org'] = ['username' => 'paul@example.org', 'name' => 'Paul', 'active' => 1]; set_setting('mailcow_anlage', json_encode(['paul@example.org' => $PB])); $r = $sync();
t($r['ok'] && mcow_box($PB)['address'] === 'paul@example.org', 'abgebrochenes Anlegen wird nachgeholt ' . implode(';', $r['errors']));
$db->prepare('INSERT INTO mailcow_zweit (address, user_id, senden, updated) VALUES (?, ?, 0, ?)')->execute(['weg@zweit.example', 987654, $now]); $sync();
t((int)$one('SELECT COUNT(*) FROM mailcow_zweit WHERE user_id = 987654') === 0, 'Zeilen gelöschter Konten verschwinden');
$P6 = auth_create('klara', $PW, $rWeb, 'Klara'); $sync(); ns_konto_sperren($P6);
t(ns_adresse_gesperrt('klara@zweit.example') && ns_freigeben('klara') && !ns_adresse_gesperrt('klara@zweit.example') && !ns_name_gesperrt('klara'), 'Name freigeben gilt auch für die zweite Domain');

echo "\n" . ($n - $fails) . "/$n bestanden (" . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
exit($fails ? 1 : 0);
