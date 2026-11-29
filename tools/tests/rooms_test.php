<?php
/**
 * Tests für 9.5 Chaträume (inc/modules/rooms.php, nexuscomm.php) – nur Testkonten, keine echten Daten.
 *   php tools/tests/rooms_test.php           (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/rooms_test.php    (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Prüft: Migration, alter Feed = #allgemein (alte Apps), Rechte (öffentlich / Community-Raum), nie 18+, Moderation je Raum
 * (löschen, Auszeit, Ausschluss, Anheften, Langsam-Modus), Raten, Auto-Moderation (zurückhalten, Mensch entscheidet), Meldeschwelle,
 * Live-Meldungen (nur IDs), Live-Prüfweg mit Schlüssel, Datenschutz (Export/Löschen in me.php, mit CSRF). Startet kurz einen PHP-Server.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnrooms-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/nexuscomm.php';
require_once __DIR__ . '/../../inc/modules/spaces.php';
require_once __DIR__ . '/../../inc/modules/vrchat.php';
require_once __DIR__ . '/../../inc/modules/toybox.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f, string $needle = ''): bool { try { $f(); return false; } catch (NcError | NxError $e) { return $needle === '' || mb_stripos($e->getMessage(), $needle) !== false; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = nc_db();
if (db_is_mysql()) foreach (['comm_posts', 'comm_rooms', 'comm_room_sanctions', 'comm_room_seen', 'comm_reports', 'comm_sanctions', 'nexus_accounts', 'nexus_devices', 'accounts'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) { /* neu */ } }
set_setting('community_wordfilter', 'verbotenwort');
$GLOBALS['__rm_live_log'] = [];

// ---------- Migration ----------
$hasCol = true; try { $db->query('SELECT room_id FROM comm_posts LIMIT 1')->fetchAll(); } catch (Throwable $e) { $hasCol = false; }
t($hasCol && count(array_intersect(['comm_rooms', 'comm_room_sanctions', 'comm_room_seen'], db_tables($db))) === 3, 'Migration 23: room_id + drei Tabellen (' . $engine . ')');

// Testkonten (VRChat-IDs) + Webseiten-Konten für den Community-Raum
$u = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-444444444444';
$A = $u('a'); $B = $u('b'); $C = $u('c'); $M = $u('d');   // A Mitglied/Owner, B fremd, C Mitglied, M Community-Moderator
foreach ([$A => 'Anna', $B => 'Ben', $C => 'Cleo', $M => 'Mod'] as $id => $nm)
    $db->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$id, $nm, time(), time()]);
$who = fn(string $id, bool $mod = false) => ['vrc_id' => $id, '_mod' => $mod, '_nsfw' => false];
$wA = $who($A); $wB = $who($B); $wC = $who($C); $wM = $who($M, true);
cs_schema();
$sdb = site_db();
$sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['RoomsT' . bin2hex(random_bytes(3))]); $role = (int)$sdb->lastInsertId();
$UID = [];
foreach (['A' => $A, 'B' => $B, 'C' => $C, 'M' => $M] as $k => $v) {
    $UID[$k] = auth_create('rm' . strtolower($k) . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $role, 'Rooms ' . $k);
    $sdb->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $UID[$k]]);
    vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$UID[$k], $v, time()]);
}

// alter Feed-Beitrag VOR den Räumen (wie ein 9.5.1-Bestand)
$db->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note) VALUES (?, 'sfw', 'Alter Feed-Beitrag', '[]', 0, ?, 0, 'visible', '')")->execute([$A, time() - 100]);
$old = (int)$db->lastInsertId();

// ---------- Raumliste ----------
$L = rm_list($wB);
$slugs = array_column($L['rooms'], 'slug');
t(array_slice($slugs, 0, 5) === ['allgemein', 'hilfe', 'welten', 'events', 'suche-gruppe'] && $L['e2e'] === false && $L['rooms'][0]['legacy'] === true, 'Standard-Räume angelegt, #allgemein = alter Feed, e2e=false');
rm_seed(); $cnt = (int)$db->query('SELECT COUNT(*) FROM comm_rooms')->fetchColumn();
t($cnt === 5, 'Anlegen der Standard-Räume ist idempotent');
$R = []; foreach ($L['rooms'] as $r) $R[$r['slug']] = $r['id'];
$feed = nc_feed($wB, 'sfw', 0, '', ['room' => $R['allgemein']]);
t(count($feed) === 1 && $feed[0]['id'] === $old, 'alter Beitrag erscheint in #allgemein (keine Daten verloren)');

// ---------- Posten + alte Apps ----------
$p1 = nc_create($wB, ['text' => 'Hallo #hilfe', 'room' => $R['hilfe']])['post'];
$p0 = nc_create($wB, ['text' => 'altes App-Posting ohne Raum'])['post'];
$legacy = nc_feed($wB, 'sfw');
t(in_array($p0['id'], array_column($legacy, 'id'), true) && !in_array($p1['id'], array_column($legacy, 'id'), true), 'alte App (ohne Raum): sieht/postet #allgemein, nichts aus anderen Räumen');
t(in_array($p1['id'], array_column(nc_feed($wA, 'sfw', 0, '', ['room' => $R['hilfe']]), 'id'), true), 'Nachricht erscheint im eigenen Raum');
t(err(fn() => nc_create($wA, ['text' => 'x', 'rating' => 'nsfw', 'room' => $R['hilfe']]), '18+'), 'nie 18+ in Räumen');
$GLOBALS['__rm_live_log'] = [];
$p2 = nc_create($wA, ['text' => 'Antwort', 'parent' => $p1['id']])['post'];
t((int)nc_post_row($p2['id'])['room_id'] === $R['hilfe'], 'Antworten erben den Raum');
t(($GLOBALS['__rm_live_log'][0] ?? []) === ['room' => $R['hilfe'], 'ev' => 'new', 'id' => $p2['id']], 'Live-Meldung enthält nur Raum, Art, ID (kein Text)');
nc_edit($wA, $p2['id'], 'Antwort geändert');
t(end($GLOBALS['__rm_live_log'])['ev'] === 'edit', 'Live-Meldung bei Änderung');
t(err(fn() => nc_edit($wB, $p2['id'], 'fremd'), 'eigene'), 'nur eigene Nachrichten bearbeiten');
t(err(fn() => nc_delete($wB, $p2['id']), 'eigene'), 'fremde Nachricht löschen verboten (ohne Moderation)');

// ---------- Community-Raum (spaces.php) ----------
$slug = 'rt-' . bin2hex(random_bytes(3));
$sdb->prepare("INSERT INTO cs_spaces (slug, name, owner_id, join_mode, visibility, status, created, updated) VALUES (?, 'Testclub', ?, 'open', 'public', 'active', ?, ?)")->execute([$slug, $UID['A'], time(), time()]);
$sid = (int)$sdb->lastInsertId();
$sdb->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, 'member', 'active', ?), (?, ?, 'mod', 'active', ?)")->execute([$sid, $UID['C'], time(), $sid, $UID['M'], time()]);
t(err(fn() => rm_create_space_room($wC, $slug, 'Lounge', ''), 'Verwaltung'), 'Chatraum anlegen nur ab Rolle „Verwaltung“');
$sr = rm_create_space_room($wA, $slug, 'Lounge', 'Club-Chat')['id'];
t(!in_array($sr, array_column(rm_list($wB)['rooms'], 'id'), true) && in_array($sr, array_column(rm_list($wC)['rooms'], 'id'), true), 'Community-Raum: nur Mitglieder sehen ihn in der Liste');
t(err(fn() => nc_feed($wB, 'sfw', 0, '', ['room' => $sr]), 'Mitglieder') && err(fn() => nc_create($wB, ['text' => 'rein', 'room' => $sr]), 'Mitglieder'), 'Nicht-Mitglied: weder lesen noch schreiben');
$sp = nc_create($wC, ['text' => 'Club intern', 'room' => $sr])['post'];
t(err(fn() => nc_thread($wB, $sp['id'])) && err(fn() => nc_react($wB, $sp['id'], '❤️')), 'Nicht-Mitglied: Nachricht auch nicht direkt abrufbar/reagierbar');
t(!in_array($sp['id'], array_column(nc_feed($wB, 'sfw', 0, $C), 'id'), true), 'Profil-Feed zeigt keine Nachrichten aus Community-Räumen');
t(err(fn() => nc_mod($wM, 'hide', ['id' => $sp['id']]), 'Community-Raum') && err(fn() => rm_mod($wM + ['vrc_id' => $M], $sr, 'delete', ['id' => $sp['id']])) === false, 'globale Moderation: kein Zugriff (Datentrennung), Raum-Moderator darf');
// Moderator M (Rolle mod) moderiert: Auszeit, Ausschluss nur bei niedrigerer Rolle
$mM = ['vrc_id' => $M, '_mod' => false, '_nsfw' => false];
t(err(fn() => rm_mod($mM, $sr, 'ban', ['vrc_id' => $A]), 'niedrigerer'), 'Raum-Moderator kann die Besitzer:in nicht sperren');
rm_mod($mM, $sr, 'timeout', ['vrc_id' => $C, 'minutes' => 5]);
t(err(fn() => nc_create($wC, ['text' => 'noch da?', 'room' => $sr]), 'Auszeit') && count(nc_feed($wC, 'sfw', 0, '', ['room' => $sr])) >= 0, 'Auszeit: lesen ja, schreiben nein');
$GLOBALS['__rm_live_log'] = [];
rm_mod($mM, $sr, 'ban', ['vrc_id' => $C]);
t(err(fn() => nc_feed($wC, 'sfw', 0, '', ['room' => $sr]), 'ausgeschlossen'), 'Ausschluss: kein Lesen mehr');
t(($GLOBALS['__rm_live_log'][0]['ev'] ?? '') === 'revoked' && ($GLOBALS['__rm_live_log'][0]['revoke'] ?? '') === tb_hash($C), 'Ausschluss: Live-Dienst wirft das Konto aus dem Raum');
rm_mod($mM, $sr, 'unban', ['vrc_id' => $C]);
t(count(nc_feed($wC, 'sfw', 0, '', ['room' => $sr])) >= 0 && !err(fn() => nc_create($wC, ['text' => 'wieder da', 'room' => $sr])), 'Sperre aufheben');
$sdb->prepare("UPDATE cs_spaces SET status = 'suspended' WHERE id = ?")->execute([$sid]);
t(err(fn() => nc_feed($wA, 'sfw', 0, '', ['room' => $sr]), 'gesperrt'), 'gesperrter Community-Raum: Chatraum zu');
$sdb->prepare("UPDATE cs_spaces SET status = 'active' WHERE id = ?")->execute([$sid]);

// ---------- Moderation öffentlicher Räume ----------
t(err(fn() => rm_mod($wB, $R['hilfe'], 'pin', ['id' => $p1['id']]), 'Moderation'), 'Anheften nur Moderation');
rm_mod($wM, $R['hilfe'], 'pin', ['id' => $p1['id']]);
$h = array_values(array_filter(rm_list($wB)['rooms'], fn($r) => $r['slug'] === 'hilfe'))[0];
t(($h['pinned']['id'] ?? 0) === $p1['id'], 'angeheftete Nachricht steht in der Raumliste');
rm_mod($wM, $R['hilfe'], 'slow', ['secs' => 30]);
nc_create($wC, ['text' => 'erste', 'room' => $R['hilfe']]);
t(err(fn() => nc_create($wC, ['text' => 'zweite', 'room' => $R['hilfe']]), 'Langsam-Modus'), 'Langsam-Modus bremst');
t(!err(fn() => nc_create($wM, ['text' => 'Mod darf', 'room' => $R['hilfe']])), 'Moderation ist vom Langsam-Modus ausgenommen');
rm_mod($wM, $R['hilfe'], 'slow', ['secs' => 0]);
t(err(fn() => rm_mod($wM, $R['hilfe'], 'ban', ['vrc_id' => $M]), 'selbst'), 'Moderation kann sich nicht selbst sperren');
t(err(fn() => rm_mod($wM, $R['welten'], 'delete', ['id' => $p1['id']]), 'nicht in diesem Raum'), 'Moderation nur für Nachrichten im eigenen Raum');
rm_mod($wM, $R['hilfe'], 'delete', ['id' => $p2['id']]);
t(nc_post_row($p2['id'])['status'] === 'deleted', 'Moderation löscht Nachricht');

// ---------- Raten ----------
$sent = 0; $limited = false;
for ($i = 0; $i < 15; $i++) { try { nc_create($wB, ['text' => 'Nachricht Nummer ' . $i . ' ' . bin2hex(random_bytes(2)), 'room' => $R['welten']]); $sent++; } catch (NcError $e) { $limited = str_contains($e->getMessage(), 'Zu viele'); break; } }
t($limited && $sent <= RM_RATE_MIN, 'Rate je Konto: höchstens ' . RM_RATE_MIN . ' Nachrichten pro Minute (' . $sent . ')');

// ---------- Auto-Moderation ----------
$hp = nc_create($wA, ['text' => 'das ist ein verbotenwort', 'room' => $R['events']]);
t($hp['post']['status'] === 'pending' && str_contains($hp['msg'], 'Prüfung'), 'Wortfilter: Nachricht wird zurückgehalten (nicht gelöscht)');
t(!in_array($hp['post']['id'], array_column(nc_feed($wB, 'sfw', 0, '', ['room' => $R['events']]), 'id'), true) && in_array($hp['post']['id'], array_column(nc_feed($wA, 'sfw', 0, '', ['room' => $R['events']]), 'id'), true), 'zurückgehalten: andere sehen nichts, Verfasser:in sieht „wartet“');
require_once __DIR__ . '/../../inc/modules/automod.php';
$q = am_db()->prepare("SELECT * FROM am_queue WHERE kind = 'room_msg' AND ref = ?"); $q->execute([$hp['post']['id']]); $qe = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
t($qe && $qe['status'] === 'open' && $qe['action'] === 'hold' && (int)$qe['scope_id'] === 0, 'Eintrag in der Prüf-Warteschlange (Bereich Webseite)');
$mq = rm_mod($wM, $R['events'], 'queue', []);
t(in_array($hp['post']['id'], array_column($mq['held'], 'id'), true), 'Raum-Warteschlange zeigt die zurückgehaltene Nachricht');
rm_mod($wM, $R['events'], 'approve', ['id' => $hp['post']['id']]);
$q->execute([$hp['post']['id']]); $qe = $q->fetch(PDO::FETCH_ASSOC); $q->closeCursor();
t(nc_post_row($hp['post']['id'])['status'] === 'visible' && $qe['status'] === 'approved', 'Mensch gibt frei → sichtbar, Warteschlange erledigt');
am_apply('room_msg', $hp['post']['id'], 'hidden');
t(nc_post_row($hp['post']['id'])['status'] === 'hidden', 'Admin → Auto-Moderation kann Raum-Nachrichten ausblenden (am_apply)');
// Meldeschwelle (Standard 3 verschiedene Meldende)
$rp = nc_create($wA, ['text' => 'strittig', 'room' => $R['events']])['post'];
foreach ([$wB, $wC, $wM] as $w) nc_report($w, $rp['id'], 'Spam');
t(nc_post_row($rp['id'])['status'] === 'hidden', 'Meldeschwelle erreicht → ausgeblendet bis zur Prüfung');
$mods = nc_mod_queue($wM);
t(!in_array($sp['id'], array_column($mods['pending'], 'id'), true), 'globale Moderations-Warteschlange ohne Community-Räume');

// ---------- Mitglieder online ----------
nc_feed($wC, 'sfw', 0, '', ['room' => $R['hilfe']]);
nc_feed($wM, 'sfw', 0, '', ['room' => $R['hilfe'], 'quiet' => true]);
$mem = array_column(rm_members($wB, $R['hilfe'])['members'], 'vrc_id');
t(in_array($C, $mem, true) && !in_array($M, $mem, true), 'online im Raum; im Privat-Modus („quiet“) erscheint man nicht');
t(err(fn() => rm_members($wB, $sr), 'Mitglieder'), 'Mitgliederliste eines Community-Raums nur für Mitglieder');

// ---------- Ungelesen + Erwähnung ----------
$last = array_values(array_filter(rm_list($wB)['rooms'], fn($r) => $r['slug'] === 'suche-gruppe'))[0]['last_id'];
nc_create($wA, ['text' => 'Hey @Ben, kommst du mit?', 'room' => $R['suche-gruppe']]);
$sg = array_values(array_filter(rm_list($wB, [$R['suche-gruppe'] => max(1, $last)])['rooms'], fn($r) => $r['slug'] === 'suche-gruppe'))[0];
t($sg['unread'] >= 1 && $sg['mention'] === true, 'Ungelesen-Zähler + Erwähnung @Name');

// ---------- Datenschutz ----------
$ex = rm_export_vrc($C);
t(count($ex['messages']) >= 2 && isset($ex['messages'][0]['room']) && str_contains($ex['note'], 'nicht Ende-zu-Ende'), 'Export: eigene Nachrichten mit Raum');

// ---------- HTTP: Live-Prüfweg, Endpunkte, me.php mit CSRF ----------
$SECRET = bin2hex(random_bytes(24));
foreach ([$B => 'b', $C => 'c'] as $id => $k) { $tok[$k] = bin2hex(random_bytes(32)); $db->prepare('INSERT INTO nexus_devices (token_hash, vrc_id, name, created, last_seen) VALUES (?, ?, ?, ?, ?)')->execute([hash('sha256', $tok[$k]), $id, 'Test', time(), time()]); }
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; auth_start_session(user_load((int)substr($_SERVER["REQUEST_URI"], 13))); echo "ok"; exit; }'
    . ' $f = ltrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/"); if (!in_array($f, ["nexuscomm.php", "me.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), ['GN_LIVE_SECRET' => $SECRET]));
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', $post = null, array $hdr = [], bool $csrf = true, bool $json = false): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; if ($csrf) $hdr = array_merge($hdr, test_csrf_hdr($jar));
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array_merge($hdr, $json ? ['Content-Type: application/json'] : [])]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json ? json_encode($post) : http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r, 'json' => json_decode($r, true)];
}
try {
    $r = req('/nexuscomm.php?a=live_rooms', '', ['token' => $tok['b']], [], false, true);
    t($r['code'] === 403, 'Live-Prüfweg ohne Schlüssel → 403');
    $r = req('/nexuscomm.php?a=live_rooms', '', ['token' => $tok['b']], ['X-GhostNode-Live: ' . $SECRET], false, true);
    t($r['code'] === 200 && $r['json']['box'] === tb_hash($B) && in_array($R['hilfe'], $r['json']['rooms'], true) && !in_array($sr, $r['json']['rooms'], true), 'Live-Prüfweg: Briefkasten + nur lesbare Räume (kein Community-Raum für Fremde)');
    $r = req('/nexuscomm.php?a=live_rooms', '', ['token' => str_repeat('0', 64)], ['X-GhostNode-Live: ' . $SECRET], false, true);
    t($r['code'] === 401, 'Live-Prüfweg: ungültiges Konto → 401');
    $r = req('/nexuscomm.php?a=rooms', '', ['token' => $tok['c']], [], false, true);
    t($r['code'] === 200 && in_array($sr, array_column($r['json']['rooms'], 'id'), true), 'Endpunkt rooms (Konto-Token)');
    $r = req('/nexuscomm.php?a=feed', '', ['token' => $tok['b'], 'rating' => 'sfw', 'room' => $sr], [], false, true);
    t($r['code'] === 400 && str_contains((string)($r['json']['error'] ?? ''), 'Mitglieder'), 'Endpunkt feed mit fremdem Community-Raum → abgelehnt');
    $r = req('/nexuscomm.php?a=post', '', ['token' => $tok['c'], 'text' => 'per HTTP', 'room' => $R['hilfe']], [], false, true);
    t($r['code'] === 200 && ($r['json']['post']['id'] ?? 0) > 0, 'Endpunkt post mit Raum');
    // me.php: Datenschutz-Center, Löschen nur mit CSRF-Token
    $jar = $tmp . '/jar_c'; req('/__testlogin/' . $UID['C'], $jar);
    $same = ['Origin: http://127.0.0.1:' . $port];
    $r = req('/me.php?tab=privacy', $jar);
    t($r['code'] === 200 && str_contains($r['body'], 'Chaträume (VRC Nexus)') && str_contains($r['body'], 'rooms_delete'), 'me.php: Chaträume im Datenschutz-Center');
    $before = rm_count_vrc($C);
    $r = req('/me.php', $jar, ['tab' => 'privacy', 'action' => 'priv', 'do' => 'rooms_delete'], $same, false);
    t($r['code'] === 403 && rm_count_vrc($C) === $before && $before > 0, 'CSRF: Löschen ohne Token → 403, nichts gelöscht');
    $r = req('/me.php', $jar, ['tab' => 'privacy', 'action' => 'priv', 'do' => 'rooms_delete'], $same);
    t(in_array($r['code'], [200, 302, 303], true) && rm_count_vrc($C) === 0, 'Datenschutz: eigene Chatraum-Nachrichten gelöscht (mit Token)');
    $r = req('/me.php?export=1', $jar);
    $ej = json_decode($r['body'], true);
    t(is_array($ej) && isset($ej['chatrooms']['messages']), 'Daten-Download enthält „chatrooms“');
} finally { proc_terminate($proc); proc_close($proc); usleep(200000); }

// Community-Raum gelöscht → Chaträume zu
cs_purge(cs_space_by_id($sid));
t(!in_array($sr, array_column(rm_list($wA)['rooms'], 'id'), true) && nc_post_row($sp['id'])['status'] === 'deleted', 'Community-Raum gelöscht → Chatraum geschlossen, Nachrichten gelöscht');

echo "\n" . ($fails ? "FEHLER: $fails von $n" : "Alle $n Tests bestanden") . " ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
