<?php
/**
 * 9.9 Lizenzen 2.0 – Tests (nur Testdaten, Test-Schlüssel, Wegwerf-Ordner; NIE gegen die echte Datenbank):
 *   php tools/tests/lic99_test.php            (SQLite)
 *   php my.php tools/tests/lic99_test.php     (MySQL/MariaDB, $GLOBALS['__db_cfg'])
 * Geprüft: Migration 4 (Klartext-Schlüssel → verschlüsselt + Hash, Übergang), Manipulation des gespeicherten Schlüssels, Geräte (merken,
 * entfernen, wieder zulassen, Grenze, Sperre entzieht/Entsperren gibt zurück), Übersicht ohne Schlüssel, Übertragung (Bestätigung, Rechte,
 * Ratenlimit, gesperrt/abgelaufen/Moderator, doppeltes Annehmen, Protokoll ohne Schlüssel), Ablauf-Erinnerung (einmal, einstellbar),
 * HTTP: a=my/a=device nur eigene Schlüssel (IDOR), me.php nur mit Anmeldung + gleicher Herkunft, fremde Übertragung nicht annehmbar.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnlic99-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;

const T_SEED_B64 = 'HLUz79JbDs9fnjbkvGd/Rffw4zO0Wuuf+N3IA1qNcco=';   // fester TEST-Server-Schlüssel (wie nexuslic_admin_test.php)
$okp = sodium_crypto_sign_keypair();                                   // TEST-Besitzer-Schlüssel (nur für diesen Lauf)
$OSK = sodium_crypto_sign_secretkey($okp);
putenv('NEXUS_WARN_TEST_PUBKEY=' . base64_encode(hex2bin('302a300506032b6570032100') . sodium_crypto_sign_publickey($okp)));
$kf = $tmp . '/nexus-lic.key'; file_put_contents($kf, T_SEED_B64 . "\n");
putenv('GN_NEXUS_LIC_KEY');
putenv('GN_NEXUS_LIC_KEY_FILE=' . $kf);

require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/nexuslic.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
/** Schlüssel wie aus der App der Besitzerin (mit dem Test-Besitzer-Schlüssel unterschrieben) */
function owner_tok(array $p): string { global $OSK; $b = b64u(json_encode($p)); return 'NXK1.' . $b . '.' . b64u(sodium_crypto_sign_detached($b, $OSK)); }

$db = nl_db();
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$U = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-444444444444';
nx_db();
foreach (['lic_keys', 'lic_log', 'lic_devices', 'lic_transfers', 'lic_remind'] as $tb) $db->exec('DROP TABLE IF EXISTS ' . $tb);
if (db_is_mysql()) foreach (['nexus_accounts', 'nexus_devices'] as $tb) $db->exec('DELETE FROM ' . $tb);
set_setting('nexuswarn_revoked', '');

// ---------- Migration 4: Schema 3 mit Klartext-Schlüsseln → verschlüsselt + Hash ----------
$db->exec("CREATE TABLE lic_keys (id TEXT PRIMARY KEY, uid TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', roles TEXT NOT NULL DEFAULT '', iat INTEGER NOT NULL DEFAULT 0,
    exp INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '', revoked INTEGER NOT NULL DEFAULT 0, revoked_src TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0,
    last_check INTEGER NOT NULL DEFAULT 0, checks INTEGER NOT NULL DEFAULT 0, last_version TEXT NOT NULL DEFAULT '', token TEXT NOT NULL DEFAULT '',
    src TEXT NOT NULL DEFAULT 'app', issued_by TEXT NOT NULL DEFAULT '', replaced_by TEXT NOT NULL DEFAULT '', ext INTEGER NOT NULL DEFAULT 0)");
$legacy = owner_tok(['v' => 1, 'id' => 'alt000000001', 'uid' => $U('a'), 'f' => ['vip'], 'iat' => time() - 100, 'exp' => 0, 'n' => '']);
$db->prepare("INSERT INTO lic_keys (id, uid, roles, iat, token) VALUES ('alt000000001', ?, 'vip', ?, ?)")->execute([$U('a'), time() - 100, $legacy]);
set_setting('nexuslic_schema', '3');
nl_schema();
$r = nl_row('alt000000001');
t(setting('nexuslic_schema', '') === NL_SCHEMA && in_array('pending_kid', db_columns($db, 'lic_transfers'), true) && !array_diff(['lic_devices', 'lic_transfers', 'lic_remind'], db_tables($db)), 'Migration 4: Tabellen angelegt (' . $engine . ')');
t($r['token'] === '' && str_starts_with((string)$r['token_enc'], 'gcm:') && $r['token_hash'] === hash('sha256', $legacy) && nl_token_get($r) === $legacy, 'Migration 4: Klartext → verschlüsselt + Hash, lesbar');
$dump = json_encode($db->query('SELECT * FROM lic_keys')->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($dump, explode('.', $legacy)[2]), 'Migration 4: Unterschrift steht nirgends mehr im Klartext in der Tabelle');
// Manipulation: anderer Hash oder kaputter Geheimtext → nichts zustellen
$bad = $r; $bad['token_hash'] = hash('sha256', 'x');
$bad2 = $r; $bad2['token_enc'] = 'gcm:' . base64_encode(random_bytes(60));
t(nl_token_get($bad) === '' && nl_token_get($bad2) === '', 'Manipulierter Geheimtext/Hash → kein Schlüssel');
// Übergang: ohne sichere Verschlüsselung bleibt der Klartext und Migration 4 wird erneut versucht (hier nachgestellt)
$db->prepare("UPDATE lic_keys SET token = ?, token_enc = '', token_hash = '' WHERE id = 'alt000000001'")->execute([$legacy]);
t(nl_token_get(nl_row('alt000000001')) === $legacy, 'Übergang: Altbestand im Klartext bleibt lesbar');
t(nl_token_migrate() && nl_row('alt000000001')['token'] === '', 'Übergang: erneuter Lauf verschlüsselt ihn');

// ---------- Nexus-Konten + GhostIDs mit VRChat-ID ----------
$mkacc = function (string $vid) use ($db) { nx_account_ensure($vid, 'T', 'test'); $tok = bin2hex(random_bytes(32)); nx_db()->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen) VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $tok), $vid, 'Test', time(), time()]); return $tok; };
$sdb = site_db();
$mkuser = function (string $name, string $vid = '') { $id = auth_create($name . bin2hex(random_bytes(2)), 'Test-Passwort-123!', 2, $name); if ($vid !== '') vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, avatar, cookies, me_json, connected_at) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$id, $vid, $name, '', vrc_encrypt(['auth' => 'test']), '{}', time()]); return $id; };
$UA = ['alice' => $mkuser('alice', $U('a')), 'bob' => $mkuser('bob', $U('b')), 'carl' => $mkuser('carl', $U('c')), 'novrc' => $mkuser('novrc')];
$uname = fn(string $k) => (string)user_load($UA[$k])['username'];
t(nl_user_vid($UA['alice']) === $U('a') && nl_user_vid($UA['novrc']) === '', 'Konto → VRChat-ID nur bei eindeutiger Verbindung');
$TA = $mkacc($U('a')); $TB = $mkacc($U('b'));

// a=mine: zugestellt wird weiter (aus dem verschlüsselten Speicher)
t(array_column(nl_mine($TA)['keys'], 'token') === [$legacy], 'a=mine: verschlüsselter Schlüssel wird zugestellt');
// neu ausgestellt: nie im Klartext
$k1 = nl_issue($U('a'), ['supporter', 'vip'], 60, 'Alice', '', 'web:test');
$r1 = nl_row($k1['id']);
t($r1['token'] === '' && nl_token_get($r1) === $k1['token'], 'Ausstellen: nur verschlüsselt + Hash gespeichert');
t(!str_contains(json_encode(nl_log_list(50)), explode('.', $k1['token'])[2]) && !str_contains(json_encode(nl_list()), 'gcm:'), 'Protokoll/Liste enthalten nie Schlüssel oder Geheimtext');

// ---------- Geräte ----------
$DEV1 = 'dev-' . str_repeat('a', 28); $DEV2 = 'dev-' . str_repeat('b', 28);
$c = nl_check($k1['token'], '9.9.0', $DEV1, 'Alice-PC');
nl_check($k1['token'], '9.9.0', $DEV2, "Laptop\x07");
nl_check($k1['token'], '9.9.0', 'zu-kurz', 'X');
$dv = nl_devices($k1['id']);
$names = array_column($dv, 'name'); sort($names);
t($c['valid'] && $names === ['Alice-PC', 'Laptop'], 'Geräte: gemerkt (ungültige ID ignoriert, Steuerzeichen raus)');
t(!str_contains(json_encode($dv), $DEV1) && !str_contains(json_encode($db->query('SELECT * FROM lic_devices')->fetchAll()), $DEV1), 'Geräte: Geräte-ID nur als Hash gespeichert');
$d1 = array_values(array_filter($dv, fn($d) => $d['name'] === 'Alice-PC'))[0]['id'];
nl_device_set($r1, $d1, true, 'web:test');
$c = nl_check($k1['token'], '9.9.0', $DEV1);
t(!$c['valid'] && !empty($c['device_removed']) && nl_check($k1['token'], '9.9.0', $DEV2)['valid'], 'Gerät entfernt → dort ungültig, andere Geräte gültig');
t(nl_check($k1['token'], '9.9.0')['valid'], 'ohne Geräte-ID (ältere App): weiter gültig');
t(throws(fn() => nl_device_set($r1, $d1, true, 'x'), '/nicht gefunden/'), 'Gerät doppelt entfernen → Fehler');
nl_device_set($r1, $d1, false, 'web:test');
t(nl_check($k1['token'], '9.9.0', $DEV1)['valid'], 'Gerät wieder zugelassen');
// Sperre entzieht alle Geräte, Entsperren gibt nur die durch die Sperre entzogenen zurück
$d2 = array_values(array_filter(nl_devices($k1['id']), fn($d) => $d['name'] === 'Laptop'))[0]['id'];
nl_device_set($r1, $d2, true, 'web:test');
nl_admin_revoke($k1['id'], true, 'web:admin');
t(!array_filter(nl_devices($k1['id']), fn($d) => !$d['removed']) && array_column(array_filter(nl_devices($k1['id']), fn($d) => $d['removed_by'] === 'revoked'), 'id') === [$d1], 'Sperren entzieht alle Geräte');
t(throws(fn() => nl_device_set(nl_row($k1['id']), $d1, false, 'x'), '/gesperrt/'), 'gesperrt: Gerät nicht wieder zulassbar');
nl_admin_revoke($k1['id'], false, 'web:admin');
$st = array_column(nl_devices($k1['id']), 'removed', 'id');
t($st[$d1] === false && $st[$d2] === true, 'Entsperren: durch die Sperre entzogene zurück, von Hand entfernte bleiben weg');
// Grenze je Schlüssel
for ($i = 0; $i < NL_DEV_MAX + 3; $i++) nl_check($k1['token'], '9.9.0', 'flood-' . str_pad((string)$i, 20, '0', STR_PAD_LEFT));
$cnt = $db->prepare('SELECT COUNT(*) FROM lic_devices WHERE kid = ? AND removed = 0'); $cnt->execute([$k1['id']]);
$cn = (int)$cnt->fetchColumn(); $cnt->closeCursor();
t($cn === NL_DEV_MAX, 'Geräte: höchstens ' . NL_DEV_MAX . ' je Schlüssel gemerkt');

// ---------- Übersicht + IDOR ----------
$ov = nl_user_overview($UA['alice']);
t($ov['linked'] && count($ov['keys']) === 2 && !str_contains(json_encode($ov), 'NXK1.') && !str_contains(json_encode($ov), 'gcm:'), 'Übersicht: eigene Schlüssel, nie der Schlüssel selbst');
t(throws(fn() => nl_key_of_vid($U('b'), $k1['id']), '/nicht gefunden/') && throws(fn() => nl_key_of_vid('', $k1['id'])) && throws(fn() => nl_key_of_vid($U('a'), "x' OR 1=1")), 'IDOR: fremder Schlüssel = „nicht gefunden“');
t(nl_user_overview($UA['novrc'])['linked'] === false, 'ohne VRChat-Verbindung: keine Schlüssel');

// ---------- Übertragen ----------
t(throws(fn() => nl_transfer_start($UA['bob'], $k1['id'], $uname('carl'), 'web:bob'), '/nicht gefunden/'), 'Übertragen: nur eigene Schlüssel');
t(throws(fn() => nl_transfer_start($UA['alice'], $k1['id'], $uname('novrc'), 'web:alice'), '/VRChat/'), 'Übertragen: Empfänger braucht VRChat-Verbindung');
t(throws(fn() => nl_transfer_start($UA['alice'], $k1['id'], 'gibtsnicht', 'web:alice'), '/Keine aktive/'), 'Übertragen: unbekanntes Konto');
t(throws(fn() => nl_transfer_start($UA['alice'], $k1['id'], $uname('alice'), 'web:alice'), '/dich selbst/'), 'Übertragen: nicht an sich selbst');
$mod = owner_tok(['v' => 1, 'id' => 'mod000000001', 'uid' => $U('a'), 'f' => ['mod'], 'iat' => time(), 'exp' => 0, 'n' => '']);
$db->prepare("INSERT INTO lic_keys (id, uid, roles, iat) VALUES ('mod000000001', ?, 'mod', ?)")->execute([$U('a'), time()]);
t(throws(fn() => nl_transfer_start($UA['alice'], 'mod000000001', $uname('bob'), 'web:alice'), '/Moderator/'), 'Übertragen: Moderator-Schlüssel nie');
$kx = nl_issue($U('a'), ['beta'], 30, '', '', 'web:test');
$db->prepare('UPDATE lic_keys SET exp = ? WHERE id = ?')->execute([time() - 5, $kx['id']]);
t(throws(fn() => nl_transfer_start($UA['alice'], $kx['id'], $uname('bob'), 'web:alice'), '/abgelaufen/'), 'Übertragen: abgelaufene nie');
$ky = nl_issue($U('a'), ['beta'], 30, '', '', 'web:test');
nl_admin_revoke($ky['id'], true, 'web:admin');
t(throws(fn() => nl_transfer_start($UA['alice'], $ky['id'], $uname('bob'), 'web:alice'), '/[Gg]esperrt/'), 'Übertragen: gesperrte nie');
$notes = [];
$GLOBALS['__nl_notify'] = function ($u, $s, $x) use (&$notes) { $notes[] = [$u, $s, $x]; return true; };
$tr = nl_transfer_start($UA['alice'], $k1['id'], strtoupper($uname('bob')), 'web:alice');
t($tr['to'] === $uname('bob') && $notes && $notes[0][0] === $UA['bob'] && !str_contains($notes[0][2], 'NXK1.'), 'Übertragung angefragt, Empfänger benachrichtigt (ohne Schlüssel)');
t(throws(fn() => nl_transfer_start($UA['alice'], $k1['id'], $uname('carl'), 'web:alice'), '/wartet schon/'), 'Übertragung: nur eine offene je Schlüssel');
t(nl_status(nl_row($k1['id'])) !== 'revoked' && count(nl_transfers_in($UA['bob'])) === 1 && !nl_transfers_in($UA['carl']), 'bis zur Bestätigung bleibt alles beim Alten');
t(throws(fn() => nl_transfer_answer($UA['carl'], $tr['id'], 'accept', 'web:carl'), '/nicht gefunden/'), 'fremdes Konto kann nicht annehmen');
$sess = fn(int $u, string $c) => vrc_db()->prepare('UPDATE accounts SET cookies = ? WHERE user_id = ?')->execute([$c, $u]);
$kfrei = nl_issue($U('a'), ['vip'], 30, '', '', 'web:test');   // ohne wartende Übertragung
foreach (['alice' => 'Absender', 'bob' => 'Empfänger'] as $who => $label) {
    $keep = vrc_account($UA[$who])['cookies']; $sess($UA[$who], '');
    t(throws(fn() => nl_transfer_answer($UA['bob'], $tr['id'], 'accept', 'web:bob'), '/VRChat neu anmelden|neu bei VRChat/') && nl_transfer_row($tr['id'])['status'] === 'pending', 'abgelaufene Sitzung (' . $label . '): nicht annehmbar, Anfrage bleibt offen');
    t(throws(fn() => nl_transfer_start($UA['alice'], $kfrei['id'], $uname('bob'), 'web:alice'), '/VRChat neu anmelden|neu bei VRChat/'), 'abgelaufene Sitzung (' . $label . '): keine neue Anfrage');
    $sess($UA[$who], $keep);
}
foreach (glob(DATA_DIR . '/nexuswarn/rate_*') ?: [] as $f) @unlink($f);   // die Versuche oben zählen nicht gegen die folgenden
t(throws(fn() => nl_transfer_answer($UA['alice'], $tr['id'], 'accept', 'web:alice'), '/nicht gefunden/'), 'Absender kann nicht selbst annehmen');
t(throws(fn() => nl_transfer_answer($UA['bob'], $tr['id'], 'cancel', 'web:bob'), '/nicht gefunden/'), 'Empfänger kann nicht „zurückziehen“');
$res = nl_transfer_answer($UA['bob'], $tr['id'], 'accept', 'web:bob');
$old = nl_row($k1['id']); $new = nl_row($res['id']);
t($res['status'] === 'accepted' && nl_status($old) === 'revoked' && $old['replaced_by'] === $res['id'] && $old['token_enc'] === '', 'Annehmen: alter Schlüssel gesperrt, „ersetzt durch“, nicht mehr zustellbar');
t(strtolower((string)$new['uid']) === $U('b') && $new['roles'] === 'supporter,vip' && (int)$new['exp'] === (int)$old['exp'] && nw_auth(nl_token_get($new))['uid'] === $U('b'), 'Annehmen: neuer Schlüssel für die VRChat-ID des Empfängers (gleiche Tags + Ablauf)');
t($new['name'] === '' && $new['note'] === 'übertragen' && (json_decode(nw_b64u(explode('.', nl_token_get($new))[1]), true)['n'] ?? '') === 'übertragen', 'Annehmen: Name/Notiz der bisherigen Person gehen nicht mit');
t(in_array($k1['id'], nw_revoked(), true), 'Annehmen: alter Schlüssel steht in der Sperrliste für nw_auth');
t(!array_filter(nl_devices($k1['id']), fn($d) => !$d['removed']), 'Annehmen: Geräte des alten Schlüssels entzogen');
t(array_column(nl_mine($TB)['keys'], 'id') === [$res['id']] && !in_array($k1['id'], array_column(nl_mine($TA)['keys'], 'id'), true), 'a=mine: Empfänger bekommt den neuen, Absender nicht mehr den alten');
t(throws(fn() => nl_transfer_answer($UA['bob'], $tr['id'], 'accept', 'web:bob'), '/erledigt/'), 'doppeltes Annehmen abgelehnt');
$acts = array_column(nl_log_list(100), 'action');
t(in_array('Übertragung angefragt', $acts, true) && in_array('Übertragen', $acts, true) && in_array('Gerät entfernt', $acts, true) && !str_contains(json_encode(nl_log_list(200)), 'NXK1.'), 'Protokoll: jeder Schritt, nie ein Schlüssel');
// ablehnen, zurückziehen, Ratenlimit, Ablauf der Anfrage
$k2 = nl_issue($U('a'), ['vip'], 30, '', '', 'web:test');
$t2 = nl_transfer_start($UA['alice'], $k2['id'], $uname('carl'), 'web:alice');
t(nl_transfer_answer($UA['carl'], $t2['id'], 'decline', 'web:carl')['status'] === 'declined' && nl_status(nl_row($k2['id'])) === 'valid', 'Ablehnen: Schlüssel bleibt beim Absender');
$t3 = nl_transfer_start($UA['alice'], $k2['id'], $uname('carl'), 'web:alice');
t(nl_transfer_answer($UA['alice'], $t3['id'], 'cancel', 'web:alice')['status'] === 'cancelled', 'Zurückziehen durch den Absender');
t(throws(fn() => nl_transfer_start($UA['alice'], $k2['id'], $uname('carl'), 'web:alice'), '/am Tag/'), 'Ratenlimit: höchstens ' . NL_XFER_DAY_LIMIT . ' Anfragen am Tag');
$db->prepare('UPDATE lic_transfers SET created = created - 90000')->execute();
$t4 = nl_transfer_start($UA['alice'], $k2['id'], $uname('carl'), 'web:alice');
$db->prepare('UPDATE lic_transfers SET expires = ? WHERE id = ?')->execute([time() - 1, $t4['id']]);
t(throws(fn() => nl_transfer_answer($UA['carl'], $t4['id'], 'accept', 'web:carl'), '/abgelaufen/') && nl_status(nl_row($k2['id'])) === 'valid', 'abgelaufene Anfrage lässt sich nicht annehmen');
// Empfänger hat inzwischen eine andere VRChat-ID → nichts passiert, neuer Schlüssel nie gültig
$db->prepare('UPDATE lic_transfers SET created = created - 90000')->execute();
$t5 = nl_transfer_start($UA['alice'], $k2['id'], $uname('carl'), 'web:alice');
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$U('d'), $UA['carl']]);
t(throws(fn() => nl_transfer_answer($UA['carl'], $t5['id'], 'accept', 'web:carl'), '/geändert/') && nl_status(nl_row($k2['id'])) === 'valid', 'VRChat-ID des Empfängers geändert → abgebrochen, alter Schlüssel bleibt');
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$U('c'), $UA['carl']]);

// ---------- Rennen: zwei Anfragen / doppeltes Annehmen → höchstens ein neuer gültiger Schlüssel ----------
$db->prepare('UPDATE lic_transfers SET created = created - 200000')->execute();
$k5 = nl_issue($U('a'), ['vip', 'beta'], 30, 'Alice', 'privat', 'web:test');
$t6 = nl_transfer_start($UA['alice'], $k5['id'], $uname('bob'), 'web:alice');
t(throws(fn() => $db->prepare("INSERT INTO lic_transfers (id, kid, from_uid, from_vrc, to_uid, to_vrc, created, expires, status, new_kid, done, pending_kid) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', '', 0, ?)")
    ->execute([bin2hex(random_bytes(12)), $k5['id'], $UA['alice'], $U('a'), $UA['carl'], $U('c'), time(), time() + 999, $k5['id']]), '/UNIQUE|Duplicate|23000/i'), 'DB: zweite offene Anfrage für denselben Schlüssel scheitert am UNIQUE-Index');
// zweite Anfrage an der Prüfung vorbei (wie ein gleichzeitiger Lauf vor dem Index) → beide annehmen
$t7 = bin2hex(random_bytes(12));
$db->prepare("INSERT INTO lic_transfers (id, kid, from_uid, from_vrc, to_uid, to_vrc, created, expires, status, new_kid, done, pending_kid) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending', '', 0, NULL)")
    ->execute([$t7, $k5['id'], $UA['alice'], $U('a'), $UA['carl'], $U('c'), time(), time() + 999]);
$a1 = nl_transfer_answer($UA['bob'], $t6['id'], 'accept', 'web:bob');
t(throws(fn() => nl_transfer_answer($UA['carl'], $t7, 'accept', 'web:carl'), '/gesperrt|übertragen/'), 'zweites Annehmen desselben Schlüssels scheitert');
$live = $db->prepare('SELECT id FROM lic_keys WHERE replaced_by = \'\' AND revoked = 0 AND roles = ? AND iat >= ?'); $live->execute(['vip,beta', time() - 60]);
$ids = $live->fetchAll(PDO::FETCH_COLUMN); $live->closeCursor();
t($ids === [$a1['id']] && nl_transfer_row($t7)['status'] === 'failed' && nl_transfer_row($t7)['pending_kid'] === null, 'höchstens ein neuer gültiger Schlüssel, zweite Anfrage „fehlgeschlagen“');
// Rückrollen: Fehler nach dem Sperren (Absender hat VRChat getrennt) → nichts gesperrt, nichts ausgestellt
foreach (glob(DATA_DIR . '/nexuswarn/*') ?: [] as $rf) if (is_file($rf) && !str_ends_with($rf, '.htaccess')) @unlink($rf);   // Versuchsbremse des Tests zurücksetzen
$k6 = nl_issue($U('a'), ['vip'], 30, '', '', 'web:test');
$db->prepare('UPDATE lic_transfers SET created = created - 200000')->execute();
$t8 = nl_transfer_start($UA['alice'], $k6['id'], $uname('carl'), 'web:alice');
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$U('e'), $UA['alice']]);
$cntK = fn() => (int)$db->query('SELECT COUNT(*) FROM lic_keys')->fetchColumn();
$before = $cntK();
t(throws(fn() => nl_transfer_answer($UA['carl'], $t8['id'], 'accept', 'web:carl'), '/Absender/') && nl_status(nl_row($k6['id'])) === 'valid' && $cntK() === $before, 'Absender nicht mehr mit der VRChat-ID verbunden → abgebrochen, nichts geändert');
vrc_db()->prepare('UPDATE accounts SET vrc_id = ? WHERE user_id = ?')->execute([$U('a'), $UA['alice']]);

// ---------- Ablauf-Erinnerung ----------
$notes = [];
$k3 = nl_issue($U('b'), ['vip'], 10, '', '', 'web:test');
t(nl_remind_days($UA['bob']) === 14 && throws(fn() => nl_remind_set($UA['bob'], 5)), 'Erinnerung: Standard 14 Tage, nur feste Auswahl');
$sent = nl_remind_cron(50, function ($u, $s, $x) use (&$notes) { $notes[] = [$u, $s, $x]; return true; });
t($sent === 1 && $notes[0][0] === $UA['bob'] && str_contains($notes[0][1], 'läuft in 10 Tagen ab') && !str_contains($notes[0][2], 'NXK1.'), 'Erinnerung: bald ablaufender Schlüssel → Nachricht an das richtige Konto');
t(nl_remind_cron(50, fn() => true) === 0, 'Erinnerung: je Schlüssel und Ablaufdatum nur einmal');
nl_extend($k3['id'], 3, 'web:test');   // neuer Ablauf (13 Tage) → neue Erinnerung erlaubt
t(nl_remind_cron(50, fn() => true) === 1, 'Erinnerung: nach Verlängerung erneut (neues Ablaufdatum)');
nl_remind_set($UA['alice'], 0);
$k4 = nl_issue($U('a'), ['vip'], 5, '', '', 'web:test');
t(nl_remind_cron(50, fn() => true) === 0, 'Erinnerung: „nie“ wird beachtet');
nl_remind_set($UA['alice'], 7);
t(nl_remind_cron(50, fn() => false) === 0 && nl_remind_cron(50, fn() => true) === 1, 'Erinnerung: fehlgeschlagene Zustellung wird beim nächsten Lauf wiederholt');
t((bool)array_filter(nl_user_notes($UA['alice']), fn($x) => str_contains($x['title'], 'läuft in 5 Tagen ab')), 'Benachrichtigungs-Center zeigt bald ablaufende Schlüssel');
nl_admin_revoke($k4['id'], true, 'web:admin');
t(!array_filter(nl_user_notes($UA['alice']), fn($x) => str_contains($x['title'], 'läuft in 5')), 'gesperrte Schlüssel: keine Erinnerung');

// ---------- HTTP: a=my / a=device (Nexus-Konto) und me.php (Anmeldung, Herkunft) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/nexuslic.php") === 0) { require "nexuslic.php"; exit; } require "me.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), ['GN_NEXUS_LIC_KEY_FILE' => $kf]);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $json = false): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $json ? array_merge($hdr, ['Content-Type: application/json']) : $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json ? json_encode($post) : http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
$login = function (string $k) use ($UA, $tmp) { $jar = $tmp . '/jar_' . $k; req('/__testlogin/' . $UA[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    $j = json_decode(req('/nexuslic.php?a=my', '', ['token' => $TB], [], true)['body'], true);
    t(($j['vrc_id'] ?? '') === $U('b') && in_array($res['id'], array_column($j['keys'] ?? [], 'id'), true) && !str_contains(json_encode($j), 'NXK1.'), 'a=my: eigene Übersicht ohne Schlüssel');
    t(req('/nexuslic.php?a=my', '', ['token' => str_repeat('0', 64)], [], true)['code'] === 401, 'a=my: ohne gültiges Konto 401');
    nl_check(nl_token_get(nl_row($res['id'])), '9.9.0', 'bob-' . str_repeat('x', 20), 'Bob-PC');
    $bd = nl_devices($res['id'])[0]['id'];
    $r = req('/nexuslic.php?a=device', '', ['token' => $TA, 'kid' => $res['id'], 'device' => $bd, 'on' => 0], [], true);
    t($r['code'] === 403 && !nl_devices($res['id'])[0]['removed'], 'IDOR a=device: fremdes Konto kann kein Gerät entfernen');
    $r = req('/nexuslic.php?a=device', '', ['token' => $TB, 'kid' => $res['id'], 'device' => $bd, 'on' => 0], [], true);
    t($r['code'] === 200 && nl_devices($res['id'])[0]['removed'], 'a=device: eigenes Gerät entfernt');
    $r = req('/nexuslic.php?a=check', '', ['token' => nl_token_get(nl_row($res['id'])), 'version' => '9.9.0', 'device' => 'bob-' . str_repeat('x', 20)], [], true);
    t(($j = json_decode($r['body'], true)) && $j['valid'] === false && !empty($j['device_removed']), 'a=check: entferntes Gerät bekommt „nicht gültig“');
    t(!in_array($res['id'], array_column(nl_mine($TB, 'bob-' . str_repeat('x', 20))['keys'], 'id'), true) && in_array($res['id'], array_column(nl_mine($TB, 'bob-' . str_repeat('y', 20))['keys'], 'id'), true), 'a=mine: auf diesem Gerät entfernter Schlüssel wird dort nicht wieder zugestellt, auf anderen schon');
    // me.php
    $jb = $login('bob'); $ja = $login('alice');
    $r = req('/me.php?tab=lic', $jb);
    t($r['code'] === 200 && str_contains($r['body'], 'Meine Lizenzen') && str_contains($r['body'], $res['id']) && str_contains($r['body'], 'Bob-PC') && !str_contains($r['body'], 'NXK1.'), 'me.php: Übersicht mit Geräten, ohne Schlüssel');
    $r = req('/me.php', $ja, ['tab' => 'lic', 'action' => 'lic_dev', 'kid' => $res['id'], 'dev' => $bd, 'on' => '1'], $same);
    t(str_contains($r['body'], 'nicht gefunden') && nl_devices($res['id'])[0]['removed'], 'IDOR me.php: fremdes Gerät nicht zulassbar');
    $r = req('/me.php', $jb, ['tab' => 'lic', 'action' => 'lic_dev', 'kid' => $res['id'], 'dev' => $bd, 'on' => '1'], ['Origin: https://boese.example']);
    t($r['code'] === 403 && nl_devices($res['id'])[0]['removed'], 'me.php: fremde Herkunft → 403');
    $r = req('/me.php', '', ['tab' => 'lic', 'action' => 'lic_xfer', 'kid' => $res['id'], 'to' => $uname('carl')], $same);
    t($r['code'] !== 200 || !str_contains($r['body'], 'Anfrage an'), 'me.php: ohne Anmeldung nichts');
    $r = req('/me.php', $jb, ['tab' => 'lic', 'action' => 'lic_dev', 'kid' => $res['id'], 'dev' => $bd, 'on' => '1'], $same);
    t(!nl_devices($res['id'])[0]['removed'], 'me.php: eigenes Gerät wieder zugelassen');
    $r = req('/me.php', $jb, ['tab' => 'lic', 'action' => 'lic_xfer', 'kid' => $res['id'], 'to' => $uname('carl')], $same);
    $tp = nl_transfers_in($UA['carl']);
    t(str_contains($r['body'], 'Anfrage an') && count($tp) === 1, 'me.php: Übertragung anfragen');
    $jc = $login('carl');
    $r = req('/me.php?tab=lic', $jc);
    t(str_contains($r['body'], 'Übertragung an dich') && str_contains($r['body'], 'Annehmen'), 'me.php: Empfänger sieht die Anfrage');
    $r = req('/me.php', $ja, ['tab' => 'lic', 'action' => 'lic_xfer_ans', 'tid' => $tp[0]['id'], 'op' => 'accept'], $same);
    t(str_contains($r['body'], 'nicht gefunden') && nl_status(nl_row($res['id'])) !== 'revoked', 'IDOR me.php: Dritte können nicht annehmen');
    $r = req('/me.php', $jc, ['tab' => 'lic', 'action' => 'lic_xfer_ans', 'tid' => $tp[0]['id'], 'op' => 'accept'], $same);
    t(str_contains($r['body'], 'Schlüssel übernommen') && nl_status(nl_row($res['id'])) === 'revoked', 'me.php: Empfänger nimmt an');
    $r = req('/me.php', $jb, ['tab' => 'lic', 'action' => 'lic_remind', 'days' => '30'], $same);
    t(nl_remind_days($UA['bob']) === 30, 'me.php: Erinnerung einstellen');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . substr((string)@file_get_contents($tmp . '/srv.log'), -4000);
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
