<?php
/**
 * Tests für die VIP-Listen (inc/modules/vip.php, vip.php, kofi.php, Admin-Reiter) – nur Testdaten und Mocks, kein echtes Ko-fi/GitHub.
 *   php tools/tests/vip_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/vip_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port) für vip.php und kofi.php. NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvip-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
putenv('GN_KOFI_TOKEN'); putenv('GN_GIST_TOKEN');
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/admin/vip_tab.php';
require_once __DIR__ . '/../../inc/core/tasks.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$GLOBALS['__vip_no_autosync'] = true;   // Gist nur dort abgleichen, wo der Test es will
$db = vip_db();
$sfx = bin2hex(random_bytes(3));
// gemeinsame Test-Datenbank (MySQL) kann Einstellungen eines früheren Laufs enthalten → zurücksetzen
foreach (['vip_gist_id' => '', 'vip_gist_owner' => '', 'vip_gist_hash' => '', 'vip_gist_files' => '[]', 'vip_gist_on' => '0', 'vip_gist_last' => '0', 'vip_kofi_review' => '0', 'vip_kofi_types' => implode(',', VIP_KOFI_TYPES), 'vip_kofi_token_enc' => '', 'vip_gist_token_enc' => '', 'vip_kofi_sub_days' => '35', 'vip_kofi_don_days' => '0'] as $sk => $sv) set_setting($sk, $sv);

// ---------- Schema / Migration ----------
vip_schema();
t(count(array_intersect(['vip_lists', 'vip_entries', 'vip_kofi_seen'], db_tables($db))) === 3 && setting('vip_schema') === VIP_SCHEMA, 'Migration 1: Tabellen vip_lists, vip_entries, vip_kofi_seen (' . $engine . ')');
t(isset(PERMISSIONS['vip.manage']) && VIP_ADMIN_TABS['vip'][2] === 'vip.manage' && isset(TASKS['vipgist']), 'Recht vip.manage, Admin-Reiter und Aufgabe „vipgist“ registriert');
t(in_array('vip.php', PAGE_IGNORE, true) && in_array('kofi.php', PAGE_IGNORE, true), 'Endpunkte erscheinen nicht im Seiten-Register');

// ---------- Listen + Einträge ----------
$vip = vip_list_save(['title' => 'VIP Test', 'slug' => 'vip-' . $sfx, 'world' => 'Neon Club', 'grp' => 'vip', 'gist' => 1]);
$kofi = vip_list_save(['title' => 'Ko-fi Test', 'slug' => 'kofi-' . $sfx, 'grp' => 'KOFI', 'kofi' => 1, 'gist' => 1]);
t(vip_list($vip)['grp'] === 'VIP' && (int)setting('vip_kofi_list') === $kofi, 'Listen angelegt (Gruppe normalisiert, Ko-fi-Liste gemerkt)');
$dup = false; try { vip_list_save(['title' => 'x', 'slug' => 'vip-' . $sfx]); } catch (InvalidArgumentException $e) { $dup = true; }
t($dup, 'gleiche Kurzadresse wird abgelehnt');
$a = vip_entry_save($vip, ['name' => '  Neon Fox  ', 'note' => 'geheime Notiz', 'grp' => '']);
vip_entry_save($vip, ['name' => '#Alpha|Wolf', 'grp' => 'staff']);
vip_entry_save($vip, ['name' => 'Old Friend', 'expires' => time() - 10]);
vip_entry_save($vip, ['name' => 'Waiting One', 'status' => 'pending']);
$same = vip_entry_save($vip, ['name' => 'neon fox', 'note' => 'neu']);
t($same === $a && count(vip_entries($vip)) === 4, 'gleicher Name (Groß/Klein, Leerzeichen) = derselbe Eintrag');
$e = vip_entry($a);
t($e['name'] === 'neon fox' && $e['nkey'] === 'neon fox' && $e['grp'] === 'VIP', 'Eintrag aktualisiert, Standardgruppe der Liste');
$bad = false; try { vip_entry_save($vip, ['name' => " \n|# "]); } catch (InvalidArgumentException $e2) { $bad = true; }
t($bad, 'leerer/unsinniger Name wird abgelehnt');
t(vip_parse_date('2030-01-31') === strtotime('2030-01-31 23:59:59') && vip_parse_date('') === 0, 'Ablaufdatum JJJJ-MM-TT → Ende des Tages, leer = dauerhaft');

$txt = vip_text(vip_list($vip));
$lines = array_values(array_filter(explode("\n", $txt), fn($l) => $l !== '' && $l[0] !== '#'));
t($lines === ['STAFF|Alpha Wolf', 'VIP|neon fox'], 'Textformat GRUPPE|Name, sortiert, ohne Abgelaufene/Ungeprüfte: ' . json_encode($lines));
t(!str_contains($txt, 'geheime') && !str_contains($txt, 'neu') && !str_contains($txt, 'Old Friend') && !str_contains($txt, 'Waiting'), 'keine Notizen, keine abgelaufenen/wartenden Einträge in der Ausgabe');
t(vip_text(vip_list($vip), 'names') === "Alpha Wolf\nneon fox\n", 'fmt=names: nur Namen, eine Zeile je Name');
t(vip_text(vip_list($vip), '', 'staff') === "# GhostNode VIP-Liste: VIP Test\n# Format: GRUPPE|Anzeigename\nSTAFF|Alpha Wolf\n", 'Filter nach Gruppe');

// ---------- Ko-fi-Webhook (in-process) ----------
$tok = 'kofi-test-' . bin2hex(random_bytes(8));
$mk = function (array $over = []) use (&$tok) {
    return json_encode(array_merge(['verification_token' => $tok, 'message_id' => 'm-' . bin2hex(random_bytes(6)), 'timestamp' => '2026-11-28T12:00:00Z', 'type' => 'Donation',
        'is_public' => true, 'from_name' => 'Kofi Kim', 'message' => 'Danke!', 'amount' => '3.00', 'url' => 'https://ko-fi.com/Home/CoffeeShop?txid=00000000-1111-2222-3333-444444444444',
        'email' => 'kim-test@example.invalid', 'currency' => 'EUR', 'is_subscription_payment' => false, 'is_first_subscription_payment' => false,
        'kofi_transaction_id' => '00000000-1111-2222-3333-444444444444', 'shop_items' => null, 'tier_name' => null], $over));
};
t(vip_kofi_handle($mk())[0] === 503, 'ohne Token: 503 (nichts gespeichert)');
vip_secret_set('kofi', $tok);
t(vip_secret_source('kofi') === 'admin' && str_starts_with(setting('vip_kofi_token_enc'), 'gcm:') && !str_contains(setting('vip_kofi_token_enc'), $tok), 'Token im Admin nur verschlüsselt gespeichert');
putenv('GN_KOFI_TOKEN=env-token-xyz');
t(vip_secret('kofi') === 'env-token-xyz' && vip_secret_source('kofi') === 'env', 'Server-Secret GN_KOFI_TOKEN hat Vorrang');
putenv('GN_KOFI_TOKEN');
t(vip_kofi_handle($mk(['verification_token' => 'falsch']))[0] === 401, 'falsches Token: 401');
t(vip_kofi_handle('kein json')[0] === 400, 'kaputte Daten: 400');
$cnt = fn() => (int)$db->query('SELECT COUNT(*) FROM vip_entries WHERE list_id = ' . (int)$kofi)->fetchColumn();
$m1 = $mk(['from_name' => 'Kofi Kim', 'message' => 'Liebe Grüße! vrc: Neon Kim ✨']);
$r1 = vip_kofi_handle($m1);
t($r1[0] === 200 && str_starts_with($r1[1], 'OK') && $cnt() === 1,   // seit 2026-12-12 hängt die Dank-Rolle für Spenden ihren Stand an („OK · Spende: …“)
  'richtiges Token: 200, Eintrag angelegt');
$k = $db->query('SELECT * FROM vip_entries WHERE list_id = ' . (int)$kofi)->fetch(PDO::FETCH_ASSOC);
t($k['name'] === 'Neon Kim ✨' && $k['grp'] === 'KOFI' && $k['source'] === 'kofi' && (int)$k['expires'] === 0 && $k['status'] === 'ok', 'Name aus „vrc: …“ in der Nachricht, Gruppe KOFI, dauerhaft');
t(vip_kofi_handle($m1) === [200, 'Schon verarbeitet.'] && $cnt() === 1, 'doppelte Zustellung (gleiche message_id) erkannt');
$all = json_encode($db->query('SELECT * FROM vip_entries')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM vip_kofi_seen')->fetchAll(PDO::FETCH_ASSOC))
     . json_encode($db->query("SELECT * FROM settings WHERE key LIKE 'vip_%'")->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC));
t(!str_contains($all, 'example.invalid') && !str_contains($all, '3.00') && !str_contains($all, 'Liebe Gr') && !str_contains($all, '00000000-1111') && !str_contains($all, 'Kofi Kim') && !preg_match('/"m-[0-9a-f]{12}"/', $all),
  'keine E-Mail, kein Betrag, keine Nachricht, keine Transaktions-ID, kein Ko-fi-Name, message_id nur als Hash gespeichert');
// Abo: verlängern
$s1 = $mk(['type' => 'Subscription', 'from_name' => 'Abo Anna', 'message' => '', 'is_subscription_payment' => true, 'is_first_subscription_payment' => true, 'tier_name' => 'Neon']);
vip_kofi_handle($s1);
$q = $db->prepare('SELECT * FROM vip_entries WHERE list_id = ? AND nkey = ?');
$q->execute([$kofi, 'abo anna']); $an = $q->fetch(PDO::FETCH_ASSOC);
t($an && abs((int)$an['expires'] - (time() + 35 * 86400)) < 60 && str_contains($an['note'], 'Neon'), 'Abo: läuft nach 35 Tagen ab (Stufe in der Notiz)');
vip_kofi_handle($mk(['type' => 'Subscription', 'from_name' => 'Abo Anna', 'is_subscription_payment' => true, 'is_first_subscription_payment' => false]));
$q->execute([$kofi, 'abo anna']); $an2 = $q->fetch(PDO::FETCH_ASSOC);
t(abs((int)$an2['expires'] - ((int)$an['expires'] + 35 * 86400)) < 60 && (int)$an2['id'] === (int)$an['id'], 'Abo-Zahlung verlängert denselben Eintrag um 35 Tage');
// Prüfmodus + privat
set_setting('vip_kofi_review', '1');
vip_kofi_handle($mk(['from_name' => 'Review Rita']));
set_setting('vip_kofi_review', '0');
vip_kofi_handle($mk(['from_name' => 'Private Paul', 'is_public' => false]));
$q->execute([$kofi, 'review rita']); $rr = $q->fetch(PDO::FETCH_ASSOC);
$q->execute([$kofi, 'private paul']); $pp = $q->fetch(PDO::FETCH_ASSOC);
t($rr['status'] === 'pending' && $pp['status'] === 'pending' && !str_contains(vip_text(vip_list($kofi)), 'Rita') && !str_contains(vip_text(vip_list($kofi)), 'Paul'), '„erst prüfen“ und private Unterstützung: Eintrag wartet, nicht in der Welt');
vip_entry_approve((int)$rr['id']);
t(str_contains(vip_text(vip_list($kofi)), 'KOFI|Review Rita'), 'nach „Freigeben“ in der Liste');
set_setting('vip_kofi_types', 'Subscription');
t(str_starts_with(vip_kofi_handle($mk(['from_name' => 'Nur Spende']))[1], 'Art ignoriert (Donation).'), 'nicht gewählte Art wird ignoriert (trotzdem 200)');
set_setting('vip_kofi_types', implode(',', VIP_KOFI_TYPES));

// ---------- Gist-Spiegel (gemocktes HTTP) ----------
$calls = [];
$GLOBALS['__vip_http'] = function ($method, $url, $headers, $body) use (&$calls) {
    $calls[] = ['m' => $method, 'u' => $url, 'h' => $headers, 'b' => json_decode((string)$body, true)];
    if (in_array('Authorization: Bearer bad-token', $headers, true)) return [401, '{"message":"Bad credentials"}'];
    return [$method === 'POST' ? 201 : 200, json_encode(['id' => 'abcdef0123456789abcdef0123456789', 'owner' => ['login' => 'ghost-test'], 'files' => []])];
};
t(vip_gist_sync() === 'Gist-Spiegel ist aus.' && !$calls, 'Gist aus: kein Aufruf');
set_setting('vip_gist_on', '1');
t(str_starts_with(vip_gist_sync(), 'Kein Gist-Token') && !$calls, 'ohne Token: Hinweis, kein Aufruf');
putenv('GN_GIST_TOKEN=bad-token');
$err = ''; try { vip_gist_sync(); } catch (RuntimeException $x) { $err = $x->getMessage(); }
t(str_contains($err, '401') && setting('vip_gist_id') === '', 'falsches Gist-Token: Fehler 401, nichts gemerkt');
putenv('GN_GIST_TOKEN=test-gist-token');
$calls = [];
$r = vip_gist_sync();
$c = $calls[0] ?? [];
t(($c['m'] ?? '') === 'POST' && ($c['u'] ?? '') === 'https://api.github.com/gists' && ($c['b']['public'] ?? null) === false && in_array('Authorization: Bearer test-gist-token', $c['h'] ?? [], true) && str_contains($r, 'angelegt'),
  'erster Abgleich legt ein geheimes Gist an (POST /gists, Bearer-Token)');
$f = $c['b']['files'] ?? [];
t(($f['vip-' . $sfx . '.txt']['content'] ?? '') === vip_text(vip_list($vip)) && ($f['vip-' . $sfx . '.names.txt']['content'] ?? '') === "Alpha Wolf\nneon fox\n" && isset($f['kofi-' . $sfx . '.txt']), 'Gist-Dateien: <slug>.txt und <slug>.names.txt je Liste');
t(vip_gist_raw_url('vip-' . $sfx . '.txt') === 'https://gist.githubusercontent.com/ghost-test/abcdef0123456789abcdef0123456789/raw/vip-' . $sfx . '.txt', 'Raw-Adresse auf gist.githubusercontent.com (ohne Commit-Kennung)');
$calls = [];
t(vip_gist_sync() === 'Gist ist aktuell.' && !$calls, 'unverändert: kein erneuter Aufruf (Hash)');
vip_entry_save($vip, ['name' => 'Gamma Ray']);
vip_list_delete($kofi);
t(setting('vip_gist_dirty') === '1', 'Änderung markiert das Gist als geändert');
vip_gist_sync();
$c = $calls[0] ?? [];
t(($c['m'] ?? '') === 'PATCH' && str_ends_with($c['u'] ?? '', '/gists/abcdef0123456789abcdef0123456789') && str_contains($c['b']['files']['vip-' . $sfx . '.txt']['content'] ?? '', 'VIP|Gamma Ray')
  && array_key_exists('kofi-' . $sfx . '.txt', $c['b']['files'] ?? []) && $c['b']['files']['kofi-' . $sfx . '.txt'] === null, 'Änderung → PATCH; Datei einer gelöschten Liste wird im Gist entfernt');
// Drosselung bei automatischem Abgleich
unset($GLOBALS['__vip_no_autosync']);
$calls = [];
set_setting('vip_gist_last', (string)time());
vip_entry_save($vip, ['name' => 'Delta']);
t(!$calls && setting('vip_gist_dirty') === '1', 'automatischer Abgleich gedrosselt (höchstens 1× pro Minute), bleibt „geändert“');
set_setting('vip_gist_last', (string)(time() - 120));
vip_entry_save($vip, ['name' => 'Epsilon']);
t(count($calls) === 1 && $calls[0]['m'] === 'PATCH' && setting('vip_gist_dirty') === '0', 'nach der Pause: Änderung wird sofort gespiegelt');
$calls = [];
t(task_run('vipgist') === 'Gist ist aktuell.' && !$calls, 'Aufgabe „vipgist“ läuft (nichts zu tun)');
$GLOBALS['__vip_no_autosync'] = true;
$db->prepare("UPDATE vip_entries SET expires = ? WHERE list_id = ? AND nkey = 'delta'")->execute([time() - 1, $vip]);
task_run('vipgist');
t(count($calls) === 1 && !str_contains($calls[0]['b']['files']['vip-' . $sfx . '.txt']['content'] ?? 'Delta', 'Delta'), 'abgelaufener Eintrag: Aufgabe aktualisiert das Gist');
unset($GLOBALS['__vip_http']);
putenv('GN_GIST_TOKEN');
set_setting('vip_gist_on', '0');

// ---------- Admin-Aktionen (Logik der Formulare) ----------
$_SESSION = [];
admin_vip_post('vip_entry_save', ['list' => $vip, 'name' => 'Admin Added', 'grp' => 'VIP', 'note' => 'x', 'expires' => '2099-12-31']);
$q->execute([$vip, 'admin added']); $ad = $q->fetch(PDO::FETCH_ASSOC);
t($ad && (int)$ad['expires'] === strtotime('2099-12-31 23:59:59') && ($_SESSION['vip_list'] ?? 0) === $vip, 'Admin: Eintrag mit Ablaufdatum hinzufügen');
$bad = false; try { admin_vip_post('vip_list_delete', ['id' => $vip, 'confirm' => 'falsch']); } catch (InvalidArgumentException $x) { $bad = true; }
t($bad && vip_list($vip), 'Admin: Liste löschen nur mit Bestätigung der Kurzadresse');
ob_start(); admin_vip_view(); $html = ob_get_clean();
t(str_contains($html, 'class="grid2"') && !preg_match('/max-width/i', $html) && str_contains($html, 'Text kopieren') && !str_contains($html, 'kofi.php') && !str_contains($html, $tok), 'Admin-Listenreiter: Masonry-Raster (.grid2), keine max-width, „Text kopieren“, Ko-fi nicht hier, kein Token im HTML');
t(substr_count($html, 'class="vip-tab') >= count(vip_lists()) + 2 && str_contains($html, 'href="admin.php?tab=vip&amp;list=' . $vip . '"') && str_contains($html, 'list=settings') && str_contains($html, 'id="vipNewModal"') && str_contains($html, 'data-open="#vipNewModal"'), 'Admin: ein Reiter je Liste + Einstellungen, „Neue Liste“ als Popup');
$_GET['list'] = 'settings';
ob_start(); admin_vip_view(); $html = ob_get_clean(); unset($_GET['list']);
t(str_contains($html, 'kofi.php') && str_contains($html, 'Gist-Spiegel') && str_contains($html, 'class="grid2"') && !str_contains($html, 'Einträge (') && ($_SESSION['vip_list'] ?? '') === 'settings' && !str_contains($html, $tok), 'Admin-Reiter „Einstellungen“: Ko-fi + Gist, keine Listeneinträge, Auswahl gemerkt, kein Token');
admin_vip_post('vip_kofi_settings', ['list' => $vip, 'group' => 'KOFI', 'sub_days' => 35, 'don_days' => 0, 'types' => VIP_KOFI_TYPES]);
t(($_SESSION['vip_list'] ?? '') === 'settings', 'nach dem Speichern der Ko-fi-Einstellungen bleibt der Reiter „Einstellungen“ offen');
$perm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($perm, "array_fill_keys(VIP_ADMIN_ACTIONS, 'vip.manage')") && str_contains($perm, 'admin_vip_post'), 'Admin-Aktionen laufen über guard_post mit Recht vip.manage (Herkunftsprüfung wie alle Reiter)');

// ---------- Sortierung + Reihenfolge ----------
$so = vip_list_save(['title' => 'Sort', 'slug' => 'sort-' . $sfx, 'grp' => 'VIP']);
vip_entry_save($so, ['name' => 'Charlie', 'grp' => 'VIP', 'created' => time() - 300]);
vip_entry_save($so, ['name' => 'alpha', 'grp' => 'ZED', 'created' => time() - 100, 'expires' => time() + 86400]);
vip_entry_save($so, ['name' => 'Bravo', 'grp' => 'VIP', 'created' => time() - 200, 'expires' => time() + 3600]);
$names = fn() => array_map(fn($r) => $r[0], vip_active($so));
t($names() === ['Bravo', 'Charlie', 'alpha'], 'Standard: Gruppe, dann Name');
$srt = function (string $k) use ($so) { $l = vip_list($so); vip_list_save(['id' => $so, 'slug' => $l['slug'], 'title' => $l['title'], 'grp' => $l['grp'], 'gist' => 1, 'sort' => $k]); };
$srt('name'); t($names() === ['alpha', 'Bravo', 'Charlie'], 'Sortierung „Name A–Z“ (Groß/Klein egal)');
$srt('new'); t($names() === ['alpha', 'Bravo', 'Charlie'], 'Sortierung „Neueste zuerst“');
$srt('old'); t($names() === ['Charlie', 'Bravo', 'alpha'], 'Sortierung „Am längsten dabei zuerst“');
$srt('expires'); t($names() === ['Bravo', 'alpha', 'Charlie'], 'Sortierung „Läuft bald ab zuerst“ (dauerhaft zuletzt)');
t(str_contains(vip_text(vip_list($so)), "VIP|Bravo\nZED|alpha\nVIP|Charlie"), 'Sortierung gilt auch für den Text der Welt');
$srt('manual'); t($names() === ['Bravo', 'alpha', 'Charlie'], 'Wechsel auf „Eigene Reihenfolge“ übernimmt die bisherige Reihenfolge');
$idOf = function (string $n) use ($so) { foreach (vip_entries($so) as $r) if ($r['name'] === $n) return (int)$r['id']; return 0; };
vip_entry_move($idOf('Charlie'), -1); t($names() === ['Bravo', 'Charlie', 'alpha'], '▲ eine Stelle nach oben');
vip_entry_move($idOf('alpha'), -2); t($names() === ['alpha', 'Bravo', 'Charlie'], '⤒ ganz nach oben');
vip_entry_move($idOf('alpha'), 2); t($names() === ['Bravo', 'Charlie', 'alpha'], '⤓ ganz nach unten');
vip_entry_save($so, ['name' => 'Delta']); t(array_slice($names(), -1) === ['Delta'] || $names()[3] === 'Delta', 'neuer Eintrag landet bei eigener Reihenfolge am Ende');
$srt('name'); vip_entry_move($idOf('Charlie'), -1); t(vip_list_sort($so) === 'manual', '▲ bei anderer Sortierung schaltet auf „Eigene Reihenfolge“');
$ord = fn() => array_map(fn($l) => (int)$l['id'], vip_lists());
$before = $ord(); $i = array_search($so, $before, true);
vip_list_move($so, -1); $after = $ord();
t($i > 0 && array_search($so, $after, true) === $i - 1, 'Reiter einer Liste nach links schieben');
vip_list_move($so, 1); t($ord() === $after ? false : array_search($so, $ord(), true) === $i, 'und wieder nach rechts');
admin_vip_post('vip_list_sort', ['id' => $so, 'sort' => 'old']);
t(vip_list_sort($so) === 'old' && ($_SESSION['vip_list'] ?? 0) === $so, 'Admin: Sortierung per Auswahl ändern');
$_GET['list'] = (string)$so; ob_start(); admin_vip_view(); $html = ob_get_clean(); unset($_GET['list']);
t(str_contains($html, 'name="sort"') && str_contains($html, 'vip_entry_move') && str_contains($html, 'vip_list_move'), 'Admin-Ansicht: Sortier-Auswahl, ▲▼ je Eintrag, Reiter verschieben');

// ---------- Ko-fi: Rohdaten, Protokoll, Hinweise, CSV-Import ----------
t(vip_kofi_body(['data' => '{"a":1}'], '') === '{"a":1}' && vip_kofi_body([], '{"b":2}') === '{"b":2}' && vip_kofi_body([], 'data=' . rawurlencode('{"c":3}')) === '{"c":3}', 'Zustellung: Feld data, JSON-Rohtext oder data=… werden erkannt');
set_setting('vip_kofi_log', '[]');
vip_kofi_log(200, 'OK', $mk(['from_name' => 'Log Lena']));
vip_kofi_log(401, 'Falsches Token.', $mk());
$lg = vip_kofi_log_list();
t(count($lg) === 2 && $lg[0]['c'] === 401 && $lg[1]['n'] === 'Log Lena' && $lg[0]['n'] === '' && !str_contains(setting('vip_kofi_log'), 'example.invalid') && !str_contains(setting('vip_kofi_log'), $tok) && !str_contains(setting('vip_kofi_log'), '3.00'), 'Protokoll: Ergebnis + Name, keine E-Mail, kein Betrag, kein Token');
for ($k = 0; $k < 30; $k++) vip_kofi_log(200, 'OK');
t(count(vip_kofi_log_list()) === 25, 'Protokoll hält höchstens 25 Einträge');
$keep = [setting('vip_kofi_list'), setting('vip_kofi_types')];
set_setting('vip_kofi_list', '0');
t(count(vip_kofi_problems()) === 1 && str_contains(vip_kofi_problems()[0], 'Liste'), 'Hinweis: keine Ziel-Liste gewählt');
set_setting('vip_kofi_list', $keep[0]);
t(vip_kofi_problems() === [], 'keine Hinweise, wenn alles eingerichtet ist');
t(vip_kofi_handle($mk(['type' => VIP_KOFI_SELFTEST]))[1] === 'Selbsttest OK.', 'Selbsttest-Zustellung legt nichts an und meldet OK');
$im = vip_list_save(['title' => 'Import', 'slug' => 'imp-' . $sfx, 'grp' => 'VIP']);
set_setting('vip_kofi_sub_days', '35'); set_setting('vip_kofi_don_days', '0');
$csv = "\xEF\xBB\xBF" . 'DateTime (UTC),From,Message,Item,Received,Given,Currency,TransactionType,TransactionId' . "\r\n"
    . gmdate('Y-m-d H:i', time() - 5 * 86400) . ',Sub Sam,,,5.00,5.00,EUR,Subscription,t1' . "\r\n"
    . gmdate('Y-m-d H:i', time() - 90 * 86400) . ',Old Sub,,,5.00,5.00,EUR,Subscription,t2' . "\r\n"
    . gmdate('Y-m-d H:i', time() - 400 * 86400) . ',Ko-fi Supporter,"vrc: Real Rita",,3.00,3.00,EUR,Donation,t3' . "\r\n"
    . gmdate('Y-m-d H:i', time() - 2 * 86400) . ',Ko-fi Supporter,,,3.00,3.00,EUR,Donation,t4' . "\r\n";
$r = vip_kofi_import_csv($csv, $im);
$imn = array_map(fn($r) => $r['name'], vip_entries($im));
t($r['added'] === 2 && $r['skipped'] === 1 && in_array('Sub Sam', $imn, true) && in_array('Real Rita', $imn, true) && !in_array('Old Sub', $imn, true), 'CSV-Import: Abo aktiv, Name aus Nachricht, abgelaufenes Abo und namenlose Zeile übersprungen');
$ss = null; foreach (vip_entries($im) as $x) if ($x['name'] === 'Sub Sam') $ss = $x;
t($ss && abs((int)$ss['expires'] - (time() + 30 * 86400)) < 120 && $ss['source'] === 'kofi' && $ss['grp'] === 'KOFI', 'CSV-Import: Ablauf ab Zahlungsdatum, Gruppe KOFI, Quelle Ko-fi');
t(vip_kofi_import_csv($csv, $im)['added'] === 0, 'CSV-Import zweimal: keine doppelten Einträge');
t(vip_kofi_import_csv("Datum;Name;Art\n" . date('d.m.Y') . ";Semi Colon;Donation\n", $im)['added'] === 1, 'CSV mit Semikolon und deutschen Spaltennamen');
$bad = false; try { vip_kofi_import_csv("foo,bar\n1,2\n", $im); } catch (InvalidArgumentException $x) { $bad = true; }
t($bad, 'CSV ohne Namensspalte: verständlicher Fehler');

// ---------- Ko-fi: großzügige Namenserkennung ----------
$pn = fn(string $m) => vip_kofi_vrc_name($m);
foreach ([['vrc: Neon Kim', 'Neon Kim'], ['vrchat: Plump', 'Plump'], ['VRC Plump', 'Plump'], ['VRChat - Plump', 'Plump'], ['VRChat name is Plump', 'Plump'], ['mein VRChat-Name ist Plump', 'Plump'],
    ['Mein VRChat ist Plump', 'Plump'], ['in vrc: Plump', 'Plump'], ['Danke! vrc: Plump, bis bald', 'Plump'], ['VRChat Name: Plump.', 'Plump'], ['vrc = "Plump"', 'Plump'], ['vrc: @Plump', 'Plump'],
    ['@Plump hier in vrc', 'Plump'], ['Plump', 'Plump'], ['  Plump_01  ', 'Plump_01'], ['Neon Kim', 'Neon Kim'], ['Ünï Çødé', 'Ünï Çødé'], ['い ろは', 'い ろは'], ['vrc: 名前テスト', '名前テスト'],
    ['VRChat name is Plump and thanks!', 'Plump'], ['vrchat (name): Plump', 'Plump']] as [$in, $want]) {
    $got = $pn($in);
    t($got === $want, 'Name erkannt: „' . $in . '“ → ' . var_export($got, true));
}
foreach (['Thanks', 'danke', 'Love', 'Thank you so much for your work!', 'Danke für alles, macht weiter so.', 'Keep it up', 'https://example.com/x', 'Great stream!', 'hi', 'x',
    'Ich liebe eure App, sie ist wirklich super', '@Plump danke', 'mail me at a@b.de', '', 'I love vrc so much', 'vrc: thanks', 'VRChat'] as $in) {
    t($pn($in) === null, 'kein Name erkannt: „' . $in . '“');
}
t(mb_strlen((string)$pn('vrc: ' . str_repeat('ä', 100))) <= 64, 'Name wird auf 64 Zeichen gekürzt');

// ---------- Ko-fi: Zuordnung merken ----------
set_setting('vip_kofi_review', '0'); set_setting('vip_kofi_types', implode(',', VIP_KOFI_TYPES));
$km = vip_list_save(['title' => 'Ko-fi Map', 'slug' => 'kmap-' . $sfx, 'grp' => 'KOFI', 'kofi' => 1]);
$mail = 'plump-' . $sfx . '@example.invalid';
vip_kofi_handle($mk(['from_name' => 'Plumpi Ko', 'email' => $mail, 'message' => 'Danke!']));
$ent = fn(string $n) => $db->prepare('SELECT * FROM vip_entries WHERE list_id = ? AND nkey = ?') && ($s = $db->prepare('SELECT * FROM vip_entries WHERE list_id = ? AND nkey = ?')) && $s->execute([$km, mb_strtolower($n)]) ? $s->fetch(PDO::FETCH_ASSOC) : null;
$e0 = $ent('Plumpi Ko');
t($e0 && $e0['source'] === 'kofi' && str_starts_with($e0['kkey'], 'e:') && strlen($e0['kkey']) === 66, 'Eintrag mit Ko-fi-Namen merkt den E-Mail-Hash (e:+64 Hex)');
$dump = json_encode($db->query('SELECT * FROM vip_entries')->fetchAll(PDO::FETCH_ASSOC)) . json_encode($db->query('SELECT * FROM vip_kofi_map')->fetchAll(PDO::FETCH_ASSOC)) . setting('vip_kofi_log');
t(!str_contains($dump, $mail) && !str_contains($dump, 'plump-' . $sfx) && !str_contains($dump, hash('sha256', $mail)), 'E-Mail weder im Klartext noch als einfacher SHA-256 gespeichert (Hash mit Seiten-Schlüssel)');
// Admin benennt um → Zuordnung gemerkt
$lgl = vip_kofi_log_list();
admin_vip_post('vip_entry_save', ['list' => $km, 'id' => (int)$e0['id'], 'name' => 'Plump', 'grp' => 'KOFI', 'note' => (string)$e0['note'], 'expires' => '']);
t(vip_kofi_map_get($e0['kkey']) === 'Plump' && count(vip_kofi_map_list()) >= 1, 'Umbenennen eines Ko-fi-Eintrags merkt die Zuordnung (nach E-Mail-Hash)');
vip_kofi_handle($mk(['from_name' => 'Plumpi Ko', 'email' => $mail, 'message' => 'Danke!', 'type' => 'Subscription', 'is_subscription_payment' => true]));
$e1 = $ent('Plump');
t($e1 && (int)$e1['id'] === (int)$e0['id'] && !$ent('Plumpi Ko') && str_contains($e1['note'], 'Name aus Zuordnung'), 'nächste Zahlung (gleiche E-Mail, anderer Ko-fi-Name egal) verlängert den VRChat-Namen');
vip_kofi_handle($mk(['from_name' => 'Ganz Anders', 'email' => $mail, 'message' => '']));
t((bool)$ent('Plump') && !$ent('Ganz Anders'), 'Zuordnung greift über die E-Mail auch bei geändertem Ko-fi-Namen');
vip_kofi_handle($mk(['from_name' => 'Plumpi Ko', 'email' => $mail, 'message' => 'vrc: Anderer Name']));
t((bool)$ent('Anderer Name'), 'ein „vrc: Name“ in der Nachricht hat Vorrang vor der Zuordnung');
// Zuordnung nach Namen (ohne E-Mail)
vip_kofi_handle($mk(['from_name' => 'Nur Name', 'email' => '', 'message' => 'Danke!']));
$e2 = $ent('Nur Name');
t($e2 && $e2['kkey'] === 'n:nur name', 'ohne E-Mail: Schlüssel ist der normalisierte Ko-fi-Name');
admin_vip_post('vip_entry_save', ['list' => $km, 'id' => (int)$e2['id'], 'name' => 'Nur VRC', 'grp' => 'KOFI', 'note' => '', 'expires' => '']);
vip_kofi_handle($mk(['from_name' => 'NUR  name', 'email' => '', 'message' => '']));
t((bool)$ent('Nur VRC') && !$ent('Nur name'), 'Zuordnung nach Namen greift bei der nächsten Zahlung (Groß/Klein, Leerzeichen egal)');
// manuell mit Notiz „Ko-fi: Name“
admin_vip_post('vip_entry_save', ['list' => $km, 'name' => 'Hand Heidi', 'grp' => 'KOFI', 'note' => 'Ko-fi: HeidiKo', 'expires' => '']);
vip_kofi_handle($mk(['from_name' => 'HeidiKo', 'email' => '', 'message' => '']));
t((bool)$ent('Hand Heidi') && !$ent('HeidiKo'), 'manuell angelegt mit Notiz „Ko-fi: Name“ → spätere Zahlung landet beim VRChat-Namen');
// Protokoll → „Name zuordnen“
$mL = $mk(['from_name' => 'Log Leo', 'email' => 'leo-' . $sfx . '@example.invalid', 'message' => 'Danke']); [$cL, $tL] = vip_kofi_handle($mL); vip_kofi_log($cL, $tL, $mL);
$lg = vip_kofi_log_list(); $li = null;
foreach ($lg as $i => $x) if (($x['f'] ?? '') === 'Log Leo') { $li = $i; break; }
t($li !== null && $lg[$li]['s'] === 'kofi' && str_starts_with($lg[$li]['k'], 'e:') && !str_contains(setting('vip_kofi_log'), 'leo-' . $sfx), 'Protokoll: Herkunft „Ko-fi-Name“, nur Hash-Schlüssel, keine E-Mail');
$bad = false; try { admin_vip_post('vip_kofi_assign', ['idx' => $li, 't' => 1, 'vrc' => 'Leo']); } catch (InvalidArgumentException $x) { $bad = true; }
t($bad, 'Zuordnen mit falschem Zeitstempel wird abgelehnt');
$msg = admin_vip_post('vip_kofi_assign', ['idx' => $li, 't' => $lg[$li]['t'], 'vrc' => 'Leo Löwe']);
t((bool)$ent('Leo Löwe') && !$ent('Log Leo') && str_contains($msg, 'umbenannt'), 'Admin: „Name zuordnen“ benennt den vorhandenen Eintrag um und merkt die Zuordnung');
vip_kofi_handle($mk(['from_name' => 'Log Leo', 'email' => 'leo-' . $sfx . '@example.invalid', 'message' => '']));
t((bool)$ent('Leo Löwe') && !$ent('Log Leo'), 'danach landet Leo unter „Leo Löwe“');
// Löschen
$cnt0 = count(vip_kofi_map_list());
admin_vip_post('vip_kofi_map_delete', ['key' => $e0['kkey']]);
t(count(vip_kofi_map_list()) === $cnt0 - 1 && vip_kofi_map_get($e0['kkey']) === null, 'Admin: Zuordnung löschen');
$bad = false; try { admin_vip_post('vip_kofi_map_delete', ['key' => 'x:evil']); } catch (InvalidArgumentException $x) { $bad = true; }
t($bad, 'Zuordnung löschen: ungültiger Schlüssel abgelehnt');
t(str_contains($perm, "'vip_kofi_assign'") || in_array('vip_kofi_assign', VIP_ADMIN_ACTIONS, true) && in_array('vip_kofi_map_delete', VIP_ADMIN_ACTIONS, true), 'neue Aktionen stehen in VIP_ADMIN_ACTIONS (CSRF/Recht vip.manage über guard_post)');

// ---------- Ko-fi: Status + „Wartet auf Prüfung“ ----------
set_setting('vip_kofi_log', '[]');
set_setting('vip_kofi_log', '[]');
$m9 = $mk(['from_name' => 'Privat Pia2', 'is_public' => false, 'email' => '', 'message' => '']);
[$c9, $t9] = vip_kofi_handle($m9); vip_kofi_log($c9, $t9, $m9);
$l9 = vip_kofi_log_list()[0];
t(vip_kofi_status($l9)[0] === 'wartet auf Prüfung (privat oder „erst prüfen“)' && vip_kofi_status($l9)[1] === 'warn' && str_contains(vip_kofi_status($l9)[2], 'Freigeben'), 'Status: privat → wartet auf Prüfung mit Hinweis');
t(str_contains(vip_kofi_status(['c' => 401, 'm' => 'Falsches Token.'])[0], 'falsches Token') && vip_kofi_status(['c' => 200, 'm' => 'Art ignoriert (Tip).'])[0] === 'Art ignoriert'
  && vip_kofi_status(['c' => 200, 'm' => 'Keine Ko-fi-Liste gewählt.'])[0] === 'keine Liste' && vip_kofi_status(['c' => 200, 'm' => 'OK', 's' => 'msg'])[0] === 'ok', 'Status: falsches Token / Art ignoriert / keine Liste / ok in Klartext');
t(count(array_filter(vip_kofi_pending(), fn($r) => $r['name'] === 'Privat Pia2')) === 1, 'Liste „wartet auf Prüfung“ enthält den privaten Eintrag');
$_GET['list'] = 'settings'; ob_start(); admin_vip_view(); $html = ob_get_clean(); unset($_GET['list']);
t(str_contains($html, 'Wartet auf Prüfung (') && str_contains($html, 'Privat Pia2') && str_contains($html, 'value="vip_entry_approve"') && str_contains($html, 'Ko-fi-Zuordnungen (') && str_contains($html, 'Name zuordnen') && !str_contains($html, $mail), 'Admin-Ansicht: Wartet auf Prüfung mit Freigeben, Zuordnungen, „Name zuordnen“, keine E-Mail');
$pid = (int)array_values(array_filter(vip_kofi_pending(), fn($r) => $r['name'] === 'Privat Pia2'))[0]['id'];
admin_vip_post('vip_entry_approve', ['id' => $pid]);
t(count(array_filter(vip_kofi_pending(), fn($r) => $r['name'] === 'Privat Pia2')) === 0 && str_contains(vip_text(vip_list($km)), 'Privat Pia2'), 'Ein Klick „Freigeben“: Eintrag erscheint in der Welt');


// ---------- 9.3: Abzeichen-Farben & Animationen ----------
t(in_array('vip_styles', db_tables($db), true) && in_array('board_bg', db_columns($db, 'vip_lists'), true) && VIP_SCHEMA === '4' && in_array('vip_kofi_map', db_tables($db), true) && in_array('kkey', db_columns($db, 'vip_entries'), true), 'Migration 3+4: vip_styles, board_bg, vip_kofi_map, vip_entries.kkey (' . $engine . ')');
$txt0 = vip_text(vip_list($vip)); $names0 = vip_text(vip_list($vip), 'names');
$lines0 = array_values(array_filter(explode("\n", $txt0), fn($l) => $l !== '' && $l[0] !== '#'));
t(!str_contains($txt0, '#@'), 'ohne Abzeichen: Text genau wie bisher (keine neuen Zeilen)');
t(vip_hex('F3C262') === '#f3c262' && vip_hex('#abc') === '#aabbcc' && vip_hex('red') === '' && vip_hex('#12345g') === '', 'Farben werden geprüft (#RGB/#RRGGBB, sonst ungültig)');
t(abs(vip_contrast('#000000', '#ffffff') - 21) < 0.01 && abs(vip_contrast('#777777', '#ffffff') - 4.48) < 0.02, 'Kontrast nach WCAG berechnet');
$bad = ''; try { vip_style_save($vip, ['grp' => 'vip', 'color' => '#1a1f2a', 'anim' => 'none']); } catch (InvalidArgumentException $x) { $bad = $x->getMessage(); }
t(str_contains($bad, '4,5:1') && !vip_styles($vip), 'zu dunkle Farbe auf dunkler Tafel wird abgelehnt (mit Hinweis)');
$st = vip_style_save($vip, ['grp' => 'vip', 'color' => '#1a1f2a', 'anim' => 'shimmer', 'fix' => 1]);
t(vip_contrast($st['color'], VIP_BOARD_BG) >= 4.5 && $st['anim'] === 'shimmer', '„automatisch anpassen“: Farbe aufgehellt bis ≥ 4,5:1 (' . $st['color'] . ')');
$st = vip_style_save($vip, ['grp' => 'staff', 'color' => '#f3c262', 'anim' => 'glow']);
t($st['text'] === '#000000' && vip_contrast($st['text'], $st['color']) >= 4.5, 'Schrift im Abzeichen automatisch (Schwarz auf Gold)');
$bad = false; try { vip_style_save($vip, ['grp' => 'staff', 'color' => '#f3c262', 'text' => '#ffffff']); } catch (InvalidArgumentException $x) { $bad = true; }
t($bad, 'eigene Schriftfarbe mit zu wenig Kontrast abgelehnt');
$bad = false; try { vip_style_save($vip, ['grp' => 'staff', 'color' => '#f3c262', 'anim' => 'blink<script>']); } catch (InvalidArgumentException $x) { $bad = true; }
t($bad && vip_styles($vip)['STAFF']['anim'] === 'glow', 'unbekannte Animation abgelehnt, alter Stil bleibt');
$txt = vip_text(vip_list($vip));
$lines = array_values(array_filter(explode("\n", $txt), fn($l) => $l !== '' && $l[0] !== '#'));
t($lines === $lines0 && in_array('STAFF|Alpha Wolf', $lines, true), 'Einträge unverändert – alte Tafeln (überspringen #-Zeilen) lesen dasselbe');
t(str_contains($txt, "#@board bg=" . VIP_BOARD_BG . "\n") && str_contains($txt, "#@style STAFF color=#f3c262 text=#000000 anim=glow\n") && preg_match('/#@style VIP color=#[0-9a-f]{6} text=#[0-9a-f]{6} anim=shimmer\n/', $txt), 'Abzeichen als Kommentarzeilen #@board / #@style');
t(vip_text(vip_list($vip), 'names') === $names0, 'fmt=names bleibt nur Namen (ohne Abzeichen-Zeilen)');
$js = vip_json(vip_list($vip));
t($js['board']['bg'] === VIP_BOARD_BG && $js['groups']->STAFF['anim'] === 'glow' && count($js['entries']) === count($lines0) && in_array(['name' => 'Alpha Wolf', 'grp' => 'STAFF'], $js['entries'], true), 'fmt=json: Tafel, Gruppen, Einträge');
vip_list_bg_set($vip, '#f7f7f2');
t(vip_board_bg(vip_list($vip)) === '#f7f7f2' && vip_style_save($vip, ['grp' => 'kofi', 'color' => '#ffd700', 'fix' => 1])['color'] !== '#ffd700'
  && vip_contrast(vip_styles($vip)['KOFI']['color'], '#f7f7f2') >= 4.5, 'heller Hintergrund: helle Farbe wird abgedunkelt');
t(array_reduce(['#777777', '#7a7a7a', '#808080', '#5a6b7c', '#3a7ab8'], fn($ok, $bgx) => $ok && vip_contrast(vip_fix_contrast('#808080', $bgx), $bgx) >= 4.5 && vip_contrast(vip_fix_contrast('#38d5e6', $bgx), $bgx) >= 4.5, true),
  'mittlere Hintergründe: „anpassen“ erreicht immer ≥ 4,5:1');
$bad = false; try { vip_list_bg_set($vip, 'url(x)'); } catch (InvalidArgumentException $x) { $bad = true; }
t($bad, 'Hintergrund nur als Farbe');
vip_list_bg_set($vip, VIP_BOARD_BG); vip_style_delete($vip, 'kofi');
t(!isset(vip_styles($vip)['KOFI']) && in_array('VIP', vip_groups($vip), true), 'Abzeichen entfernen; Gruppenliste enthält Standardgruppe');
$css = (string)file_get_contents(__DIR__ . '/../../assets/css/admin.css');
t(str_contains($css, 'prefers-reduced-motion: reduce') && preg_match('/prefers-reduced-motion: reduce\)\s*\{[^}]*vb-pulse/', $css) === 1, 'Web-Vorschau: Animationen ruhen bei „Bewegung reduzieren“');

// ---------- Endpunkte über einen eingebauten PHP-Server ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if ($p === "/kofi.php") { require "kofi.php"; exit; } require "vip.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, ?array $post = null, array $hdr = []): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
}
try {
    $r = req('/vip.php?l=vip-' . $sfx);
    t($r['code'] === 200 && stripos($r['head'], 'Content-Type: text/plain; charset=utf-8') !== false && $r['body'] === vip_text(vip_list($vip)), 'vip.php: 200, text/plain, gleicher Text wie im Admin');
    t(stripos($r['head'], 'Cache-Control: public, max-age=60') !== false && preg_match('/ETag: ("[0-9a-f]{32}")/i', $r['head'], $et), 'Cache-Header (max-age=60) und ETag');
    t(req('/vip.php?l=vip-' . $sfx, null, ['If-None-Match: ' . ($et[1] ?? '')])['code'] === 304, 'If-None-Match → 304');
    $r = req('/vip.php?l=vip-' . $sfx . '&fmt=names');
    t($r['code'] === 200 && !str_contains($r['body'], '|') && !str_contains($r['body'], '#') && str_contains($r['body'], "Alpha Wolf\n"), 'fmt=names über HTTP');
    t(req('/vip.php?l=gibtsnicht-' . $sfx)['code'] === 404, 'unbekannte Liste: 404');
    $r = req('/vip.php?l=vip-' . $sfx . '&fmt=json');
    $jj = json_decode($r['body'], true);
    t($r['code'] === 200 && stripos($r['head'], 'application/json') !== false && ($jj['groups']['STAFF']['color'] ?? '') === '#f3c262' && count($jj['entries']) === count(vip_active($vip)), 'fmt=json über HTTP');
    t(req('/vip.php?l=vip-' . $sfx, ['x' => 1])['code'] === 405, 'POST auf vip.php: 405');
    // Webhook über HTTP (Token aus der verschlüsselten Einstellung)
    $nk = vip_list_save(['title' => 'Kofi HTTP', 'slug' => 'kofih-' . $sfx, 'grp' => 'KOFI', 'kofi' => 1]);
    t(req('/kofi.php')['code'] === 405, 'kofi.php: GET → 405');
    t(req('/kofi.php', ['data' => $mk(['verification_token' => 'nope'])])['code'] === 401, 'kofi.php: falsches Token → 401');
    $body = $mk(['from_name' => 'Http Hanna']);
    $r1 = req('/kofi.php', ['data' => $body]);
    $r2 = req('/kofi.php', ['data' => $body]);
    $q->execute([$nk, 'http hanna']);
    t($r1['code'] === 200 && $r2['code'] === 200 && str_contains($r2['body'], 'Schon') && $q->fetch(PDO::FETCH_ASSOC), 'kofi.php: richtiges Token → 200 + Eintrag, Wiederholung → 200 „Schon verarbeitet“');
    t(req('/kofi.php', ['nodata' => 1])['code'] === 400, 'kofi.php: ohne Feld data → 400');
    t(str_contains(req('/vip.php?l=kofih-' . $sfx)['body'], 'KOFI|Http Hanna'), 'neuer Unterstützer sofort in der Liste');
    // Protokoll + Selbsttest über HTTP
    $q->closeCursor();   // offener Lesezeiger hält sonst (SQLite) einen alten Stand fest
    $ls = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $ls->execute(['vip_kofi_log']);
    $lg = json_decode((string)$ls->fetchColumn(), true) ?: []; $ls->closeCursor();   // vom Server-Prozess geschrieben (nicht aus dem Zwischenspeicher)
    t(($lg[0]['c'] ?? 0) === 400 && in_array(401, array_column($lg, 'c'), true) && in_array('Http Hanna', array_column($lg, 'n'), true), 'kofi.php schreibt jede Zustellung ins Protokoll (auch 400/401)');
    $r = req('/kofi.php', null, ['Content-Type: application/json']);
    $ch = curl_init('http://127.0.0.1:' . $port . '/kofi.php');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POSTFIELDS => $mk(['from_name' => 'Json Jay']), CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    curl_exec($ch); $jc = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    t($jc === 200, 'kofi.php nimmt auch reines JSON an');
    $GLOBALS['__vip_http'] = function ($m, $u, $h, $b) { parse_str((string)$b, $p); $x = req(parse_url($u, PHP_URL_PATH), $p); return [$x['code'], $x['body']]; };
    set_setting('vip_public_url', 'https://example.invalid');
    [$ok, $txt] = vip_kofi_selftest();
    t($ok && str_contains($txt, 'erfolgreich'), 'Selbsttest: Zustellung an die eigene kofi.php kommt an');
    $GLOBALS['__vip_http'] = fn() => [0, ''];
    t(vip_kofi_selftest()[0] === false && str_contains(vip_kofi_selftest()[1], 'nicht erreichbar'), 'Selbsttest: nicht erreichbar wird verständlich gemeldet');
    unset($GLOBALS['__vip_http']); set_setting('vip_public_url', '');
    $got = false;
    for ($j = 0; $j < VIP_RATE + 5 && !$got; $j++) $got = req('/vip.php?l=vip-' . $sfx)['code'] === 429;
    t($got, 'Rate-Limit greift (429)');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
