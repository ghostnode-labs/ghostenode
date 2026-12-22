<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 Ghost18 E2 Tresor (inc/modules/ghost18vault.php, g18api.php, Migration 22, Export/Löschen in inc/modules/adult94.php).
 * Tor (EIN Tor g18_gate + Einwilligung je Funktion), Not-Aus (alle außer der Besitzerin), nur Chiffretext gespeichert (Klartext abgelehnt),
 * Größen-Grenzen, unsichere scrypt-Werte abgelehnt, Versionen/Konflikte, Löschen geht immer, Widerruf/Ausschalten löschen die Blöcke der Funktion,
 * Export nur Chiffretext, Verbotsliste öffentliches Wörterbuch, Browser-Krypto (node tools/tests/g18_crypto_test.js, falls Node da ist). Nur Attrappen.
 *   php tools/tests/ghost18_vault_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ghost18_vault_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gng18v-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv', 0700, true); mkdir($tmp . '/spool', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
define('VPN_JSON', $tmp . '/vpn.json');
define('VPN_JSON_TRUST_TEST', 1);
define('VPN_SPOOL', $tmp . '/spool');
define('VPN_FRONT_FILE', $tmp . '/front.key'); file_put_contents(VPN_FRONT_FILE, bin2hex(random_bytes(32)) . "\n");
$_SERVER['REMOTE_ADDR'] = '203.0.113.51';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18api.php';
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/ghost18.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
$GLOBALS['__vpn_nomemo'] = 1;

// ---------- Migration 22 ----------
t(SITE_SCHEMA_VERSION >= 22 && (int)$db->query('PRAGMA user_version')->fetchColumn() >= 22, 'Migration 22 gelaufen (' . $engine . ')');
t(in_array('g18_vault', db_tables($db), true) && !array_diff(['user_id', 'kind', 'ver', 'data', 'updated', 'device'], db_columns($db, 'g18_vault')), 'Tabelle g18_vault mit allen Spalten');
$db->exec('DELETE FROM g18_vault'); $db->exec('DELETE FROM g18_consent'); $db->exec('DELETE FROM g18_optin');
$db->prepare('INSERT INTO g18_vault (user_id, kind, ver, data, updated, device) VALUES (?, ?, 1, ?, 1, ?)')->execute([999999, 'limits', 'x', 'web']);
t(throws(fn() => $db->prepare('INSERT INTO g18_vault (user_id, kind, ver, data, updated, device) VALUES (?, ?, 1, ?, 1, ?)')->execute([999999, 'limits', 'y', 'web'])), 'Primärschlüssel (Konto, Bereich): ein Block je Bereich');
$big = str_repeat('A', 200000);
$db->prepare('UPDATE g18_vault SET data = ? WHERE user_id = ?')->execute([$big, 999999]);
$st = $db->prepare('SELECT data FROM g18_vault WHERE user_id = ?'); $st->execute([999999]);
t(strlen((string)$st->fetchColumn()) === 200000, 'Spalte data hält große Blöcke (MySQL: kein 64-KB-TEXT)');
$db->exec('DELETE FROM g18_vault');

// ---------- Konten (wie ghost18_test.php) ----------
$PW = 'Test-Passwort-123!'; $TOTP = 'JBSWY3DPEHPK3PXP';   // nur Testwerte
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('g18vown' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$db->prepare('UPDATE users SET password_hash = ?, active = 1 WHERE id = ?')->execute([password_hash($PW, PASSWORD_DEFAULT), $owner]);
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['G18V' . $tag]); $R = (int)$db->lastInsertId();
roles_set_perms(user_load($owner), $R, [G18_PERM]);
$mkv = function (int $uid) use ($tag) {
    $va = 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")
        ->execute([$va, 'VR' . $uid, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$totp = fn(int $uid) => $db->prepare('UPDATE users SET totp_secret = ? WHERE id = ?')->execute([$TOTP, $uid]);
$A = auth_create('g18va' . $tag, $PW, $R, 'Anna');  $vaA = $mkv($A); $totp($A);   // alles erfüllt
$B = auth_create('g18vb' . $tag, $PW, $R, 'Ben');   $mkv($B); $totp($B);          // zweites Konto (Trennung)
$N = auth_create('g18vn' . $tag, $PW, $R, 'Nora');  $totp($N);                    // kein Verified 18+
$mkv($owner); $totp($owner);
$as = function (int $uid) { $_SESSION['auth'] = ['uid' => $uid, 'factors' => ['totp'], 'sid' => 'sid' . $uid]; return user_load($uid); };

// ---------- Blöcke (Attrappen im Format NXS2 – der Server kann sie nicht entschlüsseln und muss es nicht) ----------
$blk = function (int $len = 120, int $logN = 17, int $r = 8, int $p = 1) { return base64_encode('NXS2' . chr($logN) . chr($r) . chr($p) . random_bytes(16) . random_bytes(12) . random_bytes(16) . random_bytes(max(1, $len))); };
t(g18v_blob_problem('limits', $blk()) === '', 'gültiger Block (NXS2, logN 17, r 8, p 1) → angenommen');
t(g18v_blob_problem('limits', base64_encode('{"items":[{"label":"klartext"}]}')) !== '' && g18v_blob_problem('limits', '{"klartext":1}') !== '', 'Klartext (JSON, auch Base64) → abgelehnt');
t(g18v_blob_problem('limits', $blk(120, 10)) !== '' && g18v_blob_problem('limits', $blk(120, 21)) !== '' && g18v_blob_problem('limits', $blk(120, 17, 1)) !== '' && g18v_blob_problem('limits', $blk(120, 17, 8, 5)) !== '', 'unsichere/fremde scrypt-Werte → abgelehnt');
t(g18v_blob_problem('limits', base64_encode('NXS2' . chr(17) . chr(8) . chr(1) . random_bytes(20))) !== '', 'zu kurz (ohne IV/Tag) → abgelehnt');
t(g18v_blob_problem('limits', base64_encode('XXS2' . chr(17) . chr(8) . chr(1) . random_bytes(80))) !== '', 'fremdes Format → abgelehnt');
t(g18v_blob_problem('limits', $blk(65536)) === 'Der Block ist zu groß.' && g18v_blob_problem('fantasy', $blk(65536)) === '' && g18v_blob_problem('fantasy', $blk(262144)) !== '', 'Größen-Grenze je Bereich');
t(g18v_blob_problem('xyz', $blk()) !== '' && g18v_reason(null, 'xyz') === 'unbekannt', 'nur bekannte Bereiche (E2 + E3: limits, fantasy, block, trust, kinks, keys, collection)');
t(g18v_blob_problem('limits', $blk() . "\n") !== '' && g18v_blob_problem('limits', '') !== '', 'kein Base64 mit Fremdzeichen, nicht leer');

// ---------- Tor ----------
$uA = $as($A);
t(g18v_reason($uA, 'limits') === 'optin' && throws(fn() => g18v_get($uA, 'limits')) && throws(fn() => g18v_put($uA, 'limits', 0, $blk())), 'ohne Opt-in: Lesen/Schreiben gesperrt');
g18_optin_set($uA, true, true);
t(g18v_reason($uA, 'limits') === '' && g18v_reason($uA, 'block') === '', 'Grenzen & Sicherheit: nur das Tor (keine Einwilligung)');
t(g18v_reason($uA, 'fantasy') === 'einwilligung' && g18v_reason($uA, 'trust') === 'einwilligung' && throws(fn() => g18v_put($uA, 'fantasy', 0, $blk()), '/Einwilligung/'), 'Fantasien, Vertrauen & Fürsorge: Einwilligung nötig');
g18_consent_set($uA, 'fantasie', true); g18_consent_set($uA, 'vertrauen', true);
t(g18v_reason($uA, 'fantasy') === '' && g18v_reason($uA, 'trust') === '', 'nach Einwilligung offen');
$uN = $as($N);
t(g18v_reason($uN, 'limits') === 'alter' && throws(fn() => g18v_get($uN, 'limits')), 'ohne Verified 18+ → gesperrt');
t(g18v_reason(null, 'limits') === 'login', 'nicht angemeldet → gesperrt');
$uA = $as($A); $pv = $uA; $pv['preview'] = 5;
t(g18v_reason($pv, 'limits') === 'vorschau' && throws(fn() => g18v_delete($pv)), '„Ansicht als Rolle“: weder lesen noch löschen');

// ---------- Schreiben, Versionen, Konflikte ----------
$b1 = $blk(); $r = g18v_put($uA, 'limits', 0, $b1);
t($r['ok'] && $r['ver'] === 1, 'erster Block → Version 1');
$g = g18v_get($uA, 'limits');
t($g['ver'] === 1 && $g['data'] === $b1 && $g['device'] === 'web', 'Lesen liefert genau den Chiffretext + Version');
$st = $db->prepare('SELECT data FROM g18_vault WHERE user_id = ? AND kind = ?'); $st->execute([$A, 'limits']);
t((string)$st->fetchColumn() === $b1, 'in der Datenbank steht nur der Block (Chiffretext)');
$b2 = $blk(); $r = g18v_put($uA, 'limits', 1, $b2);
t($r['ok'] && $r['ver'] === 2, 'Änderung auf aktueller Version → Version 2');
$r = g18v_put($uA, 'limits', 1, $blk());
t(!$r['ok'] && $r['conflict'] && $r['ver'] === 2 && $r['data'] === $b2 && g18v_get($uA, 'limits')['data'] === $b2, 'veraltete Grundversion → Konflikt, aktueller Block zurück, nichts überschrieben');
$r = g18v_put($uA, 'limits', 0, $blk());
t(!$r['ok'] && $r['conflict'] && $r['ver'] === 2, '„neu anlegen“, obwohl schon vorhanden → Konflikt');
$r = g18v_put($uA, 'block', 5, $blk());
t(!$r['ok'] && $r['conflict'] && $r['ver'] === 0, 'Version zu einem fehlenden Block → Konflikt (Version 0)');
t(throws(fn() => g18v_put($uA, 'limits', 2, base64_encode('{"a":1}'))) && g18v_get($uA, 'limits')['ver'] === 2, 'Klartext über die Schnittstelle → abgelehnt, nichts gespeichert');
t(throws(fn() => g18v_put($uA, 'limits', -1, $blk())), 'negative Version → abgelehnt');
t(throws(fn() => g18v_put($uA, 'xyz', 0, $blk())) && g18v_row($A, 'xyz') === null, 'unbekannter Bereich wird nie gespeichert');
t(g18v_put($uA, 'block', 0, $blk(), "<b>PC</b>\n")['ok'] && g18v_row($A, 'block')['device'] === 'bPCb', 'Gerätename bereinigt');
$fb = $blk(500); $tb = $blk(300); t(g18v_put($uA, 'fantasy', 0, $fb)['ok'] && g18v_put($uA, 'trust', 0, $tb)['ok'], 'Fantasien + Vertrauen gespeichert');
// Review E2: ohne (Web-)Einwilligung einer Funktion verlässt deren Block den Server auch nicht zum Passwort-Abgleich (z. B. später nur in der App eingewilligt)
$db->prepare('DELETE FROM g18_consent WHERE user_id = ? AND feature IN (?, ?)')->execute([$A, 'fantasie', 'vertrauen']);
$pr = [g18v_probe($uA, 'limits'), g18v_probe($uA, 'block')];
t(!in_array($fb, $pr, true) && !in_array($tb, $pr, true) && $pr[0] !== '' && g18v_probe($uA, 'xyz') !== $tb, 'Passwort-Abgleich: nie ein Block einer Funktion ohne Einwilligung');
g18_consent_set($uA, 'fantasie', true); g18_consent_set($uA, 'vertrauen', true);
t(g18v_probe($uA, 'xyz') !== '' && strlen(g18v_probe($uA, 'fantasy')) < strlen($fb), 'Passwort-Abgleich: kürzester ANDERER eigener Block');
$uB = $as($B); g18_optin_set($uB, true, true);
t(g18v_get($uB, 'limits')['data'] === '' && g18v_probe($uB, 'limits') === '', 'anderes Konto sieht nie fremde Blöcke');
g18v_put($uB, 'limits', 0, $blk());
$meta = g18v_meta($A);
t(array_keys($meta) === ['block', 'fantasy', 'limits', 'trust'] && $meta['limits']['ver'] === 2 && !isset($meta['limits']['data']), 'Übersicht: nur Version/Größe/Zeit, kein Inhalt');

// ---------- Not-Aus ----------
$uA = $as($A);
set_setting('discord_nsfw_off', '1');
t(g18v_reason($uA, 'limits') === 'panik' && throws(fn() => g18v_get($uA, 'limits')) && throws(fn() => g18v_put($uA, 'limits', 2, $blk())) && throws(fn() => g18v_export($uA)), 'Not-Aus: Lesen, Schreiben, Export gesperrt');
t(g18v_probe($uA, 'limits') === '', 'Not-Aus: auch kein Block zum Passwort-Abgleich');
$uO = $as($owner); g18_optin_set($uO, true, true);
t(g18v_reason($uO, 'limits') === '' && g18v_put($uO, 'limits', 0, $blk())['ok'], 'Not-Aus: die Besitzerin bleibt drin (wie das Tor)');
$uA = $as($A);
t(g18v_delete($uA, ['trust']) === 1 && g18v_row($A, 'trust') === null, 'Not-Aus: Löschen geht immer');
set_setting('discord_nsfw_off', '');

// ---------- Widerruf / Ausschalten / Löschen ----------
g18_consent_set($uA, 'vertrauen', true); g18v_put($uA, 'trust', 0, $blk());
g18_consent_set($uA, 'fantasie', false);
t(g18v_row($A, 'fantasy') === null && g18v_row($A, 'trust') !== null && g18v_row($A, 'limits') !== null, 'Widerruf der Einwilligung löscht genau die Blöcke dieser Funktion');
g18_optin_set($uA, false);
t(g18v_row($A, 'trust') === null && g18v_row($A, 'limits') !== null && g18v_row($A, 'block') !== null, 'Ausschalten löscht die Blöcke aller Funktionen mit Einwilligung (Grenzen/Sperrliste bleiben bis „Tresor löschen“)');
t(g18v_delete($uA, ['limits']) === 1 && g18v_row($A, 'limits') === null && g18v_row($A, 'block') !== null, 'Löschen ohne Opt-in geht (einzelner Bereich)');
t(g18v_delete($uA) === 1 && g18v_meta($A) === [] && g18v_meta($B) !== [], 'Tresor löschen (alle) – nur die eigenen Blöcke');
t(throws(fn() => g18v_delete(null)), 'nicht angemeldet → nichts gelöscht');

// ---------- Export ----------
g18_optin_set($uA, true, true); $eb = $blk(); g18v_put($uA, 'limits', 0, $eb);
$ex = g18v_export($uA);
t($ex['format'] === 'NXS2' && count($ex['blocks']) === 1 && $ex['blocks'][0]['data'] === $eb && $ex['blocks'][0]['kind'] === 'limits', 'Export: alle eigenen Blöcke als Chiffretext');
$uN = $as($N); t(throws(fn() => g18v_export($uN)), 'Export ohne Tor → abgelehnt');
$uA = $as($A);
require_once $root . '/inc/modules/adult94.php';
$col = a94_collect($A, $vaA);
t(isset($col['data']['g18_vault'], $col['data']['g18_optin']) && $col['data']['g18_vault'][0]['data'] === $eb && in_array('g18_vault', $col['areas'], true), 'daten18.php-Export (GN18): enthält Tresor (Chiffretext), Opt-in');
$sealed = a94_seal($col, 'Export-Passwort-1');
t(!str_contains($sealed, $eb) && a94_open($sealed, 'Export-Passwort-1')['data']['g18_vault'][0]['data'] === $eb, 'daten18.php-Export ist zusätzlich mit dem Export-Passwort verschlüsselt');
$cnt = a94_counts($A, $vaA);
t(($cnt['g18_vault'] ?? 0) === 1, 'daten18.php zählt Tresor-Blöcke (ohne Inhalt)');
$del = a94_delete($A, $vaA, 'test');
t(($del['g18_vault'] ?? 0) === 1 && g18v_meta($A) === [] && !g18_optin_on($A) && g18v_meta($B) !== [], 'daten18.php „alle 18+-Daten löschen“: Tresor, Opt-in und Einwilligungen weg – nur eigene');
// Review E2: Konto löschen (me_delete, admin.php einzeln + Sammelaktion) entfernt alle Ghost18-Daten des Kontos
t(g18v_meta($B) !== [] && g18_optin_on($B), 'Konto B hat Tresor + Opt-in');
g18_delete_user($B);
$cB = $db->prepare('SELECT COUNT(*) FROM g18_consent WHERE user_id = ?'); $cB->execute([$B]);
t(g18v_meta($B) === [] && !g18_optin_on($B) && (int)$cB->fetchColumn() === 0, 'Konto löschen: Tresor, Opt-in, Einwilligungen weg');
t(substr_count((string)file_get_contents($root . '/admin.php'), 'konto_loeschen($u)') === 2 && str_contains((string)file_get_contents($root . '/inc/modules/me.php'), 'konto_loeschen($u)') && str_contains((string)file_get_contents($root . '/inc/modules/konto_loeschen.php'), "'g18_delete_user'"), 'me_delete und beide Lösch-Wege in admin.php rufen g18_delete_user (über konto_loeschen)');

// ---------- Endpunkt + Seite (Quelltext) ----------
$api = (string)file_get_contents($root . '/g18api.php');
t(str_contains($api, 'g18_headers()') && str_contains($api, 'guard_post()') && str_contains($api, 'csrf_valid()') && str_contains($api, 'same_origin_request()'), 'g18api.php: Kopfzeilen, CSRF auch bei GET, Herkunft');
t(preg_match("/case 'get':\s*if \(\(\\\$why = g18v_reason\(/", $api) === 1 && preg_match("/case 'g18v_put':.*?g18v_reason\(/s", $api) === 1 && preg_match("/case 'g18v_export':.*?g18_gate\(/s", $api) === 1, 'g18api.php: Lesen/Schreiben über das Tor des Bereichs, Export über das Tor');
t(preg_match("/case 'g18v_del':(?:(?!case ').)*g18v_delete\(/s", $api) === 1 && preg_match("/case 'g18v_del':(?:(?!case ').)*g18_gate/s", $api) === 0, 'g18api.php: Löschen ohne Tor (geht immer)');
t(in_array('g18api.php', PAGE_IGNORE, true) && in_array('g18api.php', SUPPORT_NEVER, true), 'g18api.php nie im Seitenregister/Menü, keine Support-Einblendung');
t(!in_array('g18v_put', TWOFA_NO2FA_FREE, true) && !in_array('g18v_export', TWOFA_NO2FA_FREE, true), 'Schreiben/Export nie aus einer Anmeldung ohne 2FA');
$vaA = $mkv($A); $uA = $as($A); g18_optin_set($uA, true, true);   // a94_delete hat NSFW ausgeschaltet
$pg = g18_render_shell(['me' => $uA, 's' => 'grenzen']);
t(str_contains($pg, 'data-g18v-kind="limits"') && str_contains($pg, 'assets/js/g18-crypto.js') && str_contains($pg, 'assets/js/g18-vault.js') && str_contains($pg, '[[Platzhalter: vault_limits')
  && str_contains($pg, G18_TEXT_CORE['vault_intro']['de']), 'Grenzen-Seite: Tresor-Gerüst, Skripte, Grok-Platzhalter, Schutzsatz vom Code');
$pf = g18_render_shell(['me' => $uA, 's' => 'fantasie']);
t((str_contains($pf, 'Einwilligen') || str_contains($pf, 'Allem zustimmen')) && !str_contains($pf, 'data-g18v-kind'), 'Fantasien ohne Einwilligung → Einwilligung (Karte bzw. Sammel-Seite), kein Tresor');
$ps = g18_render_shell(['me' => $uA, 's' => 'sicherheit']);
t(str_contains($ps, 'data-g18v-kind="block"') && str_contains($ps, 'value="g18v_export"') && str_contains($ps, 'value="g18v_wipe"'), 'Sicherheit: Sperrliste + Tresor verwalten (Export, Löschen)');
$po = g18_render_shell(['me' => $uA, 's' => 'overview']);
t(!str_contains($po, 'g18-crypto.js'), 'Tresor-Skripte nur auf Tresor-Seiten');
t(!preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $pg . $ps) && !preg_match('/\son[a-z]+\s*=/i', $pg . $ps), 'kein Inline-Skript (strenge CSP)');
$uN = $as($N); $pn = g18_render_shell(['me' => $uN, 's' => 'grenzen']);
t(!str_contains($pn, 'data-g18v-kind') && !str_contains($pn, 'data-g18v-bar') && str_contains($pn, G18_LOCK_SIGNAL) && str_contains($pn, 'assets/js/g18-tresor.js'), 'ohne Tor: kein Tresor-Gerüst, stattdessen Sperr-Signal (Browser verwirft den gespeicherten Schlüssel)');
$jsv = (string)file_get_contents($root . '/assets/js/g18-vault.js') . (string)file_get_contents($root . '/assets/js/g18-crypto.js');
t(!preg_match('/localStorage|sessionStorage|indexedDB|\.innerHTML\s*=|insertAdjacentHTML|eval\(|new Function/', $jsv), 'Browser-Code: kein Web-Speicher, kein innerHTML/eval');
$jst = (string)file_get_contents($root . '/assets/js/g18-tresor.js');
preg_match_all('/localStorage\.(\w+)\(([^,)]*)/', $jst, $lsm, PREG_SET_ORDER);
t(count($lsm) === 3 && !array_filter($lsm, fn($m) => !in_array($m[1], ['getItem', 'setItem'], true) || $m[2] !== 'MARK') && str_contains($jst, "MARK = 'g18v_locked'")
  && str_contains($jst, 'setItem(MARK, String(Math.max(o, at)))'), 'g18-tresor.js: localStorage nur für den Sperr-Marker (eine Uhrzeit, kein Geheimnis)');
t(preg_match("/function lock\(reason\) \{\s*markLocked\(Date\.now\(\)\);/", $jst) === 1, 'Sperren setzt den Marker ZUERST (synchron), dann erst das Löschen in IndexedDB');
$adm = (string)file_get_contents($root . '/admin.php');
t(str_contains($adm, "<?php if (\$mode !== 'panel'): ?>\n<div hidden data-g18v-cfg=\"{&quot;v&quot;:1,&quot;lock&quot;:1}\"></div>") && str_contains($adm, 'src="assets/js/g18-tresor.js?v='), 'Anmeldeseite: Sperr-Signal – gespeicherter Tresor-Schlüssel wird vor jeder (neuen) Anmeldung gelöscht');
t(A94_G18_EPOCH === 'g18_vault_epoch', 'Sperr-Zähler im Präfix g18_ (nicht im allgemeinen Datenexport me.php)');
t(str_contains($jst, 'indexedDB.open(') && !preg_match('/sessionStorage|document\.cookie|\.innerHTML\s*=|insertAdjacentHTML|eval\(|new Function|exportKey|importKey/', $jst)
  && str_contains($jst, 'kr.snapshot()') && !str_contains($jst, G18_DISPLAY), 'g18-tresor.js: nur IndexedDB mit dem Schlüsselbund (CryptoKey), kein localStorage/sessionStorage/Cookie, kein Export von Schlüsseln');
$jsc = (string)file_get_contents($root . '/assets/js/g18-crypto.js');
t(str_contains($jsc, "k.extractable !== false") && preg_match("/importKey\('raw', raw, \{ name: 'AES-GCM' \}, false,/", $jsc) === 1, 'Tresor-Schlüssel nie exportierbar (Ableiten und Zurückholen prüfen es)');
t(str_contains($jst, "'g18_optout', 'g18v_wipe', 'a94_private_on', 'logout'") && str_contains($jst, 'BroadcastChannel') && str_contains($jst, "act: 'ping'") && str_contains($jst, 'r.bind !== cfg.bind')
  && str_contains($jst, "lock('recht')") && str_contains($jst, "lock('ablauf')") && str_contains($jst, "if (cfg.lock) { lock('tor'); return; }"), 'g18-tresor.js: Sperren bei Ausschalten/Tresor löschen/Privat, alle Tabs, Bindung/Recht je Abfrage, Ablauf, Sperr-Signal');
t(!str_contains($jsv, G18_DISPLAY), 'öffentliche Skripte ohne Anzeigenamen');
$g18p = (string)file_get_contents($root . '/g18.php');
t((bool)preg_match("/case 'g18v_wipe':.*?'LÖSCHEN'.*?g18v_delete\(\\\$me, \[\]\)/s", $g18p), 'g18.php: Tresor löschen nur mit Haken + „LÖSCHEN“');
$sw = (string)file_get_contents($root . '/sw.js');
t((bool)preg_match('#/\\\\/g18\[\^/\]\*\$/#', $sw) && preg_match('#^/g18[^/]*$#', '/g18api.php') === 1, 'Service-Worker fasst g18api.php nie an');

// ---------- EIN Tresor für alles, Offen-Dauer, Recht „dauerhaft offen“ (Besitzerin 2026-12-19) ----------
$uA = $as($A);
g18_consent_set($uA, 'fantasie', true);
$db->prepare('DELETE FROM g18_vault WHERE user_id = ?')->execute([$A]);
$bl = $blk(); $bf = $blk(); $bt = $blk();
g18v_put($uA, 'limits', 0, $bl); g18v_put($uA, 'fantasy', 0, $bf);
$db->prepare('INSERT INTO g18_vault (user_id, kind, ver, data, updated, device) VALUES (?, ?, 3, ?, 1, ?)')->execute([$A, 'trust', $bt, 'app']);   // z. B. von der App, ohne Web-Einwilligung
$all = g18v_all($uA);
t(array_keys($all) === ['fantasy', 'limits'] && $all['limits'] === ['ver' => 1, 'data' => $bl] && !isset($all['trust']), 'act=all: alle eigenen Blöcke der offenen Bereiche – ohne Einwilligung („trust“) verlässt nichts den Server');
$uB = $as($B); g18_optin_set($uB, true, true);
t(!array_intersect(array_column(g18v_all($uB), 'data'), [$bl, $bf, $bt]), 'act=all: nie Blöcke anderer Konten');
$uN = $as($N); t(throws(fn() => g18v_all($uN)) && throws(fn() => g18v_all(null)), 'act=all: ohne Tor abgelehnt');
$uA = $as($A);
// Umstellung (Migration A) läuft im Browser über g18v_put mit Version: nur der neu verschlüsselte Block ersetzt den alten, ein veralteter Stand nie
$nb = $blk();
t(g18v_put($uA, 'fantasy', 1, $nb)['ok'] && g18v_row($A, 'fantasy')['data'] === $nb && !g18v_put($uA, 'fantasy', 1, $blk())['ok'] && g18v_row($A, 'fantasy')['data'] === $nb
  && g18v_row($A, 'limits')['data'] === $bl && g18v_row($A, 'trust')['data'] === $bt, 'Umstellung: neu verschlüsselter Block nur über die Version, alles andere bleibt unverändert (kein Datenverlust)');
$api = (string)file_get_contents($root . '/g18api.php');
t(preg_match("/case 'all':\s*if \(\(\\\$why = g18_gate\(\\\$me\)\) !== ''\) g18api_out\(403/", $api) === 1 && str_contains($api, "'blocks' => (object)g18v_all(\$me)")
  && preg_match("/case 'ping':.*?g18v_client_cfg\(\\\$me\)/s", $api) === 1, 'g18api.php: act=all hinter dem Tor, ping liefert Bindung + Recht');

// Bindung des gespeicherten Schlüssels
$b0 = g18v_bind($uA);
t(strlen($b0) === 32 && g18v_bind($uA) === $b0 && g18v_bind(null) === '' && g18v_bind($pv) === '', 'Bindung: fest je Anmeldung, leer ohne Anmeldung/in der Vorschau');
$_SESSION['auth']['sid'] = 'sid-neu' . $A; $b1 = g18v_bind($uA);
t($b1 !== $b0, 'Abmelden/neu anmelden (andere Sitzung) → andere Bindung → Schlüssel verworfen');
g18v_delete($uA, ['block']); $b2 = g18v_bind($uA);
t($b2 === $b1, 'einen Bereich löschen ändert die Bindung nicht');
$cnt = count(g18v_meta($A)); g18v_lock_bump($A); $b3 = g18v_bind($uA);
t($b3 !== $b2 && count(g18v_meta($A)) === $cnt, '„Sperren“-Zähler: neue Bindung, keine Daten gelöscht');
a94_private_set($vaA, true, 'test'); $b4 = g18v_bind($uA); a94_private_set($vaA, false, 'test');
t($b4 !== $b3 && g18v_bind($uA) === $b4, 'Ein-Klick-Privat (auch über die App, je VRChat-Konto) → neue Bindung (Privat aus öffnet ihn nicht wieder)');
set_setting(G18V_PANIC_EPOCH, bin2hex(random_bytes(8))); $b5 = g18v_bind($uA);
t($b5 !== $b4, 'Not-Aus-Zähler → neue Bindung für alle (auch die Besitzerin)');
$bls = (string)file_get_contents($root . '/inc/modules/botlink.php');
t((bool)preg_match("/function botlink_nsfw_set.*?if \(!\\\$on\) set_setting\('g18v_panic_epoch', bin2hex\(random_bytes/s", $bls) && G18V_PANIC_EPOCH === 'g18v_panic_epoch', 'Not-Aus einschalten (botlink_nsfw_set, eine Stelle für Webseite/App/Bot) würfelt den Not-Aus-Zähler');
g18_optin_set($uA, false); $b6 = g18_optin_on($A) ? '' : g18v_bind($uA);
g18_optin_set($uA, true, true);
t($b6 !== $b5 && g18v_bind($uA) === $b6, 'Ausschalten (Opt-out) → neue Bindung');
g18v_delete($uA); $b7 = g18v_bind($uA);
t($b7 !== $b6, 'ganzen Tresor löschen → neue Bindung');
require_once $root . '/inc/modules/adult94.php';
a94_delete($A, '', 'test'); g18_optin_set($uA, true, true);
t(g18v_bind($uA) !== $b7, '„alle 18+-Daten löschen“ (daten18.php) → neue Bindung');
$vaA = $mkv($A); $uA = $as($A); g18_optin_set($uA, true, true);

// Einstellungen für den Browser + Recht „dauerhaft offen“
$cfg = g18v_client_cfg($uA);
t($cfg['v'] === 1 && $cfg['uid'] === $A && $cfg['bind'] === g18v_bind($uA) && $cfg['ttl'] === 7200 && $cfg['dauer'] === false && empty($cfg['lock']), 'Browser-Einstellungen: Konto, Bindung, 2 Stunden, ohne Recht nicht dauerhaft');
t(g18v_client_cfg($uN = $as($N)) === ['v' => 1, 'lock' => 1] && g18v_client_cfg(null) === ['v' => 1, 'lock' => 1], 'ohne Tor: nur Sperr-Signal');
$uA = $as($A);
roles_set_perms(user_load($owner), $R, [G18_PERM, G18V_PERM_DAUER]);
t(g18v_dauer_allowed($uA) && g18v_client_cfg($uA)['dauer'] === true, 'Recht vergeben → „dauerhaft offen“ erlaubt');
$pd = g18_render_shell(['me' => $uA, 's' => 'grenzen']);
t(str_contains($pd, 'name="g18v_mode" value="dauer"') && str_contains($pd, 'name="g18v_mode" value="2h" checked'), 'mit Recht: Wahl „Dauerhaft offen (dieses Gerät)“ neben 2 Stunden (Standard 2 h)');
set_setting('discord_nsfw_off', '1');
t(!g18v_dauer_allowed($uA) && g18v_client_cfg($uA) === ['v' => 1, 'lock' => 1], 'Not-Aus: kein „dauerhaft“, Sperr-Signal');
set_setting('discord_nsfw_off', '');
roles_set_perms(user_load($owner), $R, [G18_PERM]);
t(!g18v_dauer_allowed($uA) && g18v_client_cfg($uA)['dauer'] === false, 'Recht entzogen → beim nächsten Aufruf/Ping „dauer: false“ → Browser verwirft den Schlüssel');
$pg2 = g18_render_shell(['me' => $uA, 's' => 'grenzen']);
t(!str_contains($pg2, 'value="dauer"') && str_contains($pg2, 'data-g18v-lockall') && str_contains($pg2, 'Jetzt sperren') && str_contains($pg2, 'data-g18v-cfg="{&quot;v&quot;:1,&quot;uid&quot;:' . $A), 'ohne Recht: nur 2 Stunden; „Jetzt sperren“; Einstellungen maskiert in der Seite');
t(strpos($pg2, 'g18-crypto.js') < strpos($pg2, 'g18-tresor.js') && strpos($pg2, 'g18-tresor.js') < strpos($pg2, 'g18-vault.js') && substr_count($pg2, 'g18-tresor.js') === 1, 'Skript-Reihenfolge: Verschlüsselung → EIN Tresor → Bereich');
$uO = $as($owner);
t(g18v_dauer_allowed($uO), 'Besitzerin: „dauerhaft offen“ immer erlaubt');
$uA = $as($A);
$po2 = g18_render_shell(['me' => $uA, 's' => 'overview']);
t(str_contains($po2, 'g18-tresor.js') && !str_contains($po2, 'g18-crypto.js') && str_contains($po2, 'data-g18v-bar') && !str_contains($po2, 'name="g18v_mode"'), 'Übersicht: Tresor-Leiste mit „Jetzt sperren“ (ohne Entsperren/Dauer-Wahl)');
$neu = g18_render_neutral('panik') . g18_render_optin();
t(substr_count($neu, G18_LOCK_SIGNAL) === 2 && substr_count($neu, 'assets/js/g18-tresor.js') === 2 && !str_contains($neu, G18_DISPLAY), 'neutrale Seite + Opt-in: Sperr-Signal (Schlüssel löschen, alle Tabs), kein Anzeigename');
$pk = g18_render_shell(['me' => $uA, 's' => 'grenzen']);
t(str_contains($pk, 'data-g18v="drop"') && str_contains($pk, 'g18v-foreign'), 'Bereich mit anderem Passwort: Hinweis + „Nur diesen Bereich löschen“ (Übernahme mit altem Passwort, nie automatisch gelöscht)');
$node2 = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node2 !== '') {
    exec(escapeshellarg($node2) . ' ' . escapeshellarg($root . '/tools/tests/g18_tresor_test.js') . ' 2>&1', $out2, $rc2);
    t($rc2 === 0, 'EIN Tresor (Node): Ablauf 2 h, dauerhaft nur mit Recht, Bindung, ein Passwort für alle Salze, Umstellung/Übernahme ohne Datenverlust, nur nicht exportierbare Schlüssel' . ($rc2 ? "\n" . implode("\n", array_slice($out2, -8)) : ''));
}

// ---------- Wörterbuch / Verbotsliste ----------
$pubDict = (string)file_get_contents($root . '/assets/js/site-dict.js');
$forbidden = [G18_DISPLAY, 'Tresor-Passwort', 'Tresor verwalten', 'Aftercare', 'Safeword', 'Tabus', 'Berührung', 'Kleidung & Avatar', 'Fantasie', 'Widerrufen löscht auch die Tresor-Daten'];
$found = array_values(array_filter($forbidden, fn($w) => stripos($pubDict, $w) !== false));
t($found === [], 'site-dict.js (öffentlich) ohne Tresor-/18+-Begriffe' . ($found ? ': ' . implode(', ', $found) : ''));
$gd = g18_dict();
t(isset($gd['en']['Tresor-Passwort'], $gd['fr']['Verschlüsselt speichern'], $gd['ja']['Tresor verwalten'], $gd['en']['Verschlüsselt gespeichert (Version #).']), 'neue Tresor-Texte im Ghost18-Wörterbuch (hinter dem Tor)');
$pubTsv = ''; foreach (glob($root . '/assets/i18n/*.tsv') as $f) $pubTsv .= (string)file_get_contents($f);
$inPub = array_values(array_filter(array_keys($gd['en']), fn($de) => str_contains($pubTsv, "\n" . $de . "\t")));
t($inPub === [], 'keine Zeile des Ghost18-Wörterbuchs zusätzlich in assets/i18n' . ($inPub ? ': ' . implode(', ', $inPub) : ''));
t(isset(G18_TEXT_GROUPS['tresor']) && g18_text_group_keys('tresor') === ['vault_intro', 'vault_limits', 'vault_fantasy', 'vault_block', 'vault_trust', 'vault_manage'] && str_contains(g18_text_prompt('tresor'), 'vault_manage'), 'Grok-Gruppe „Tresor“ mit festen Schlüsseln');
$sch = json_encode(array_map('g18v_schema', array_keys(G18V_KINDS)), JSON_UNESCAPED_UNICODE);
t(!str_contains($sch, '<') && g18v_schema('trust')['max'] === 50 && g18v_schema('block')['max'] === 500, 'Felder je Bereich (Grenzen wie in der App: 50 Vertrauen, 500 Sperrliste)');

// ---------- Browser-Krypto (Node) ----------
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '') echo "--   Node fehlt – tools/tests/g18_crypto_test.js übersprungen\n";
else {
    exec(escapeshellarg($node) . ' ' . escapeshellarg($root . '/tools/tests/g18_crypto_test.js') . ' 2>&1', $out, $rc);
    t($rc === 0, 'Browser-Krypto (Node): App-Testvektoren, scrypt, Ent-/Verschlüsseln, falsches Passwort' . ($rc ? "\n" . implode("\n", array_slice($out, -8)) : ''));
}

@array_map('unlink', glob($tmp . '/sess_*') ?: []);
echo "\n" . ($fails ? "$fails von $n Tests FEHLGESCHLAGEN" : "Alle $n Tests bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
