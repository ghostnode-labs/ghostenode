<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für GhostCommunity E6-1 „🔒-Kanäle im Browser“ (inc/modules/community_enc.php, community_rooms.php, rooms.php rm_enc_*) – nur Testkonten,
 * Zufalls-„Chiffretext“, eigene Signaturschlüssel; kein Netz außer 127.0.0.1.
 *   php tools/tests/community_enc_test.php        (SQLite)      php tools/ci/my.php tools/tests/community_enc_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gncenc-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/gchooks.php';
require_once $root . '/inc/modules/community_enc.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
/** Fehlertext einer Aktion ('' = kein Fehler) */
function err(callable $f): string { try { $f(); return ''; } catch (NcError | NxError | CsError $e) { return $e->getMessage() ?: get_class($e); } }
function has(string $msg, string $needle): bool { return $msg !== '' && mb_stripos($msg, $needle) !== false; }
/** keine interne Konto-Nummer in einer Ausgabe (öffentliche Kennungen haben immer 12 Zeichen) */
function no_uid(array $o): bool { return !preg_match('/gn_[0-9]{1,10}(?![a-z0-9])/', json_encode($o)); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo 'Datenbank: ' . $engine . "\n";
$db = site_db(); $nc = nc_db();
set_setting('spaces_enabled', '1'); set_setting('spaces_min_age_days', '0'); set_setting('spaces_max_per_user', '5');
$GLOBALS['__rm_live_log'] = [];
$tag = bin2hex(random_bytes(3));

// ---------- Testkonten: ann (Besitz, VRChat), bob/cat/eve/fay (nur GhostID), vic (VRChat, App), dan (Fremd), nob (ohne Recht) ----------
$mkRole = function (string $name, array $perms) use ($db, $tag): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$rUse = $mkRole('EncUse', ['community.use']); $rNone = $mkRole('EncNone', []);
$U = [];
foreach (['ann', 'bob', 'cat', 'vic', 'eve', 'fay', 'dan', 'nob', 'gus'] as $k) {
    $U[$k] = auth_create('ce' . $k . $tag, 'Test-Passwort-123!', $k === 'nob' ? $rNone : $rUse, 'CE ' . ucfirst($k));
    $db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() - 60 * 86400), $U[$k]]);
}
$vrcId = fn(string $c) => 'usr_' . str_repeat($c, 8) . '-1111-2222-3333-' . substr(md5($c . $tag), 0, 12);
$VRC = ['ann' => $vrcId('a'), 'vic' => $vrcId('c')];
foreach ($VRC as $k => $v) vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$U[$k], $v, time()]);
$user = fn(string $k) => user_load($U[$k]);
$A = fn(string $k, string $act, array $in = [], array $extra = []) => gid_action($extra + $user($k), $act, $in);
$gn = fn(string $k) => 'gn_' . $U[$k];
foreach (array_keys($U) as $k) if (!in_array($k, ['nob', 'gus'], true)) gid_who($user($k));
$ID = []; foreach ($U as $k => $u) $ID[$k] = $VRC[$k] ?? 'gn_' . $u;
$PUB = fn(string $k) => nx_cid_out($ID[$k]);
$KEYS = [];
$device = function (string $k, string $id) use (&$KEYS): void {
    $kp = sodium_crypto_sign_keypair(); $pk = sodium_crypto_sign_publickey($kp);
    $KEYS[$k] = ['sk' => sodium_crypto_sign_secretkey($kp), 'pk' => $pk, 'dev' => substr(hash('sha256', $pk), 0, 16)];
    nc_db()->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen) VALUES (?, ?, 'x', ?, 1, 'x', 'x', ?, ?)")->execute([$KEYS[$k]['dev'], $id, base64_encode($pk), time(), time()]);
};

// ---------- Server + 🔒-Kanal anlegen ----------
$SID = (int)$A('ann', 'room_server_create', ['name' => 'Enc Raum', 'slug' => 'enc-' . $tag, 'join_mode' => 'open', 'visibility' => 'public', 'terms' => '1'])['server'];
$code = $A('ann', 'room_invite', ['server' => $SID, 'uses' => 20, 'days' => 7])['code'];
foreach (['bob', 'cat', 'vic'] as $k) $A($k, 'room_join', ['code' => $code]);
$mkCh = fn(string $k, array $x = [], array $extra = []) => $A($k, 'room_channel_save', $x + ['server' => $SID, 'name' => 'geheim', 'enc' => '1'], $extra);
t(has(err(fn() => $mkCh('ann')), 'App'), '🔒 anlegen ohne Chat-Gerät → abgelehnt, mit Hinweis');
foreach (['ann', 'bob', 'vic'] as $k) $device($k, $ID[$k]);
t(has(err(fn() => $mkCh('ann', [], ['preview' => 5])), 'Ansicht als Rolle'), '🔒 anlegen nie in „Ansicht als Rolle“');
t(has(err(fn() => $mkCh('bob')), 'Kanäle verwalten'), '🔒 anlegen ohne Recht → rm_channel_save lehnt ab (trotz Gerät)');
t(err(fn() => $mkCh('ann', ['server' => 0])) !== '' && (int)$nc->query('SELECT COUNT(*) FROM comm_rooms WHERE space_id = 0 AND enc = 1')->fetchColumn() === 0, 'nie 🔒 im GhostNode-Server');
$ENC = (int)$mkCh('ann')['id'];
t($ENC > 0 && rm_room($ENC)['enc'] === 1, '🔒-Kanal im Web angelegt (mit Chat-Gerät)');
$TXT = (int)$A('ann', 'room_channel_save', ['server' => $SID, 'name' => 'offen', 'enc' => 'false'])['id'];
t(rm_room($TXT)['enc'] === 0, 'enc=false legt einen Text-Kanal an');
$A('ann', 'room_channel_save', ['server' => $SID, 'id' => $ENC, 'name' => 'geheim', 'enc' => '1', 'slow' => 0], ['preview' => 0]);
$find = fn(array $l, int $id) => array_values(array_filter($l['rooms'], fn($c) => $c['id'] === $id))[0] ?? null;
$c = $find($A('bob', 'room_list'), $ENC); $c2 = $find($A('bob', 'room_list', ['e2e' => '1']), $ENC);
t($c && $c['perms'] === [] && !isset($c['last_id']) && $c2['can_write'] === true && isset($c2['last_id'], $c2['unread']) && $c2['mod'] === false, 'room_list: Rechte und Zähler für 🔒 nur mit e2e');

// ---------- Mitglieder, Epoche, gn-Konten ----------
t(rm_epoch(7, ['gn_testtesttest', 'usr_aaaaaaaa-1111-2222-3333-444444444444', 'usr_cccccccc-1111-2222-3333-444444444444']) === '347b56c7e906a9c9f0a32a5896d407d7', 'Epoche wie im gemeinsamen Testvektor „raum-mit-gn“');
t(rm_epoch(7, [$ID['bob'], $ID['ann']]) === rm_epoch(7, [$PUB('bob'), $ID['ann']]) && rm_epoch(7, [$ID['bob']]) === substr(hash('sha256', 'nexus-room-epoch|7|' . $PUB('bob')), 0, 32), 'Epoche über die öffentliche Kennung, nie gn_<Nummer>');
$M = $A('bob', 'enc_members', ['room' => $ENC]);
$by = array_column($M['members'], 'devices', 'vrc_id');
$want = [$PUB('ann'), $PUB('bob'), $PUB('cat'), $PUB('vic')]; $got = array_keys($by); sort($want, SORT_STRING); $sorted = $got; sort($sorted, SORT_STRING);
t($sorted === $want && no_uid($M) && gid_pub_ok($PUB('cat')), 'Mitglieder: VRChat- und gn-Konten, gn nur öffentlich');
t($by[$PUB('cat')] === [] && $by[$PUB('bob')][0]['device'] === $KEYS['bob']['dev'] && $by[$PUB('bob')][0]['ik_sig'] === base64_encode($KEYS['bob']['pk']), 'Geräte je Mitglied; ohne Gerät = leere Liste (wird übersprungen)');
t($M['me'] === $PUB('bob') && $M['room'] === $ENC && $M['channel']['server'] === $SID && $M['access']['write'] === true && $M['access']['mod'] === false, 'eigene Kennung, Kanal-Kopf, eigene Rechte');
$app = fn(string $k, bool $mod = false) => ['vrc_id' => $ID[$k], '_mod' => $mod, '_nsfw' => false];   // wie nc_who (App)
$appM = nx_out_public(rm_enc_members($app('vic'), $ENC));
t($appM['epoch'] === $M['epoch'] && $appM['members'] === $M['members'], 'App und Web: dieselbe Mitgliederliste und Epoche');

// ---------- Senden und Lesen ----------
$mk = function (string $k, string $text, ?string $epoch = null) use (&$KEYS, $ENC, $M) {
    $mid = bin2hex(random_bytes(8)); $ts = (int)(microtime(true) * 1000);
    $env = ['v' => 1, 's' => bin2hex(random_bytes(8)), 'i' => 0, 'c' => base64_encode(random_bytes(48)), 'sig' => base64_encode(random_bytes(64))];
    return ['mid' => $mid, 'ts' => $ts, 'text' => $text, 'env' => $env,
        'body' => ['room' => (string)$ENC, 'mid' => $mid, 'dev' => $KEYS[$k]['dev'], 'epoch' => $epoch ?? $M['epoch'], 'env' => json_encode($env)],   // wie ein Formular: env als JSON-Text
        'rsig' => base64_encode(sodium_crypto_sign_detached(rm_report_payload($ENC, $mid, $ts, $text), $KEYS[$k]['sk']))];
};
$m1 = $mk('bob', "KLARTEXT-EINS\nzweite Zeile");
$r1 = $A('bob', 'enc_send', $m1['body']);
t(($r1['ok'] ?? false) && $r1['id'] > 0, 'gn-Konto sendet in den 🔒-Kanal');
$row = $nc->query('SELECT * FROM comm_room_enc WHERE id = ' . (int)$r1['id'])->fetch(PDO::FETCH_ASSOC);
t($row['author'] === $ID['bob'] && !str_contains(json_encode($row), 'KLARTEXT'), 'gespeichert: nur Umschlag + Metadaten');
t(has(err(fn() => $A('bob', 'enc_send', $mk('bob', 'x', 'alt')['body'])), '(epoch)'), 'alte Epoche → Fehlertext mit „(epoch)“');
t(has(err(fn() => $A('bob', 'enc_send', ['dev' => $KEYS['ann']['dev']] + $mk('bob', 'x')['body'])), 'Gerät'), 'nur eigene Geräte');
foreach (['Klartext', '', '{"v":1}', json_encode(['v' => 1, 's' => ['x']] + $m1['env'])] as $bad) t(has(err(fn() => $A('bob', 'enc_send', ['env' => $bad] + $mk('bob', 'x')['body'])), 'Ungültige'), 'ungültiger Umschlag abgelehnt: ' . substr($bad, 0, 20));
t(has(err(fn() => $A('bob', 'enc_send', ['env' => json_encode(['c' => base64_encode(random_bytes(RM_ENC_MAX))] + $m1['env'])] + $mk('bob', 'x')['body'])), 'zu groß'), 'Nachricht über 64 KB abgelehnt');
t(has(err(fn() => $A('bob', 'enc_send', $mk('bob', 'x')['body'], ['preview' => 5])), 'Ansicht als Rolle'), 'Senden nie in „Ansicht als Rolle“');
$m2 = $mk('vic', 'Aus der App');
$r2 = rm_enc_post($app('vic'), $ENC, ['mid' => $m2['mid'], 'dev' => $KEYS['vic']['dev'], 'epoch' => $M['epoch'], 'env' => $m2['env']]);
$H = $A('bob', 'enc_history', ['room' => $ENC, 'before' => '0', 'quiet' => '0']);
$HA = nx_out_public(rm_enc_history($app('vic'), $ENC));
t($H === $HA && array_column($H['items'], 'id') === [$r1['id'], $r2['id']] && $H['items'][0]['author'] === $PUB('bob') && $H['items'][0]['env'] === $m1['env'] && no_uid($H), 'App und Web lesen dasselbe, Autor:in öffentlich');
t(array_column($A('bob', 'enc_history', ['room' => $ENC, 'after' => (string)$r1['id']])['items'], 'id') === [$r2['id']]
    && array_column($A('bob', 'enc_history', ['room' => $ENC, 'before' => (string)$r2['id']])['items'], 'id') === [$r1['id']], 'vor / nach');
$seen = fn() => (int)$nc->query('SELECT COUNT(*) FROM comm_room_seen WHERE room_id = ' . $ENC . " AND vrc_id = '" . $gn('cat') . "'")->fetchColumn();
$A('cat', 'enc_history', ['room' => $ENC, 'quiet' => '1']); $A('cat', 'enc_history', ['room' => $ENC], ['preview' => 5]);
t($seen() === 0 && count($A('cat', 'enc_members', ['room' => $ENC], ['preview' => 5])['members']) === 4, '„Ansicht als Rolle“: lesen ja, ohne Anwesenheit zu schreiben');
$A('cat', 'block', ['id' => $PUB('vic'), 'on' => '1']);
t(array_column($A('cat', 'enc_history', ['room' => $ENC])['items'], 'id') === [$r1['id']] && array_column($A('vic', 'enc_history', ['room' => $ENC])['items'], 'author') === [$PUB('bob'), $PUB('vic')]
    && count($A('cat', 'enc_members', ['room' => $ENC])['members']) === 4, 'Blockierte: Nachrichten ausgeblendet, Mitgliederliste (Schlüssel) unverändert');
$A('cat', 'block', ['id' => $PUB('vic'), 'on' => '0']);

// ---------- Zugriff: Nichtmitglied, ohne Recht, Text-Kanal, unbekannt ----------
$all = [['enc_members', []], ['enc_history', []], ['enc_send', $mk('bob', 'x')['body']], ['enc_delete', ['id' => $r1['id']]], ['enc_report', ['id' => $r1['id'], 'text' => 'x', 'reason' => 'y']],
    ['enc_pins', []], ['enc_pin', ['id' => $r1['id']]], ['enc_unpin', ['id' => $r1['id']]], ['enc_queue', []], ['enc_done', ['report' => '1']], ['enc_sanction', ['do' => 'ban', 'vrc_id' => $PUB('bob')]]];
$denied = function (string $k, int $room) use ($A, $all): array { $bad = []; foreach ($all as [$act, $in]) if (err(fn() => $A($k, $act, ['room' => (string)$room] + $in)) === '') $bad[] = $act; return $bad; };
$before = (string)$nc->query('SELECT COUNT(*) FROM comm_room_enc')->fetchColumn();
t($denied('dan', $ENC) === [], 'Nichtmitglied: jede enc_-Aktion abgelehnt');
t($denied('nob', $ENC) === [] && has(err(fn() => $A('nob', 'enc_members', ['room' => $ENC])), 'Recht'), 'ohne community.use: alles abgelehnt');
t($denied('ann', $TXT) === [] && has(err(fn() => $A('ann', 'enc_members', ['room' => $TXT])), 'kein verschlüsselter'), 'Text-Kanal: keine enc_-Aktion');
t($denied('ann', 999999) === [] && has(err(fn() => $A('bob', 'enc_alles', ['room' => $ENC])), 'Unbekannte Aktion'), 'unbekannter Kanal / unbekannte Aktion');
t((string)$nc->query('SELECT COUNT(*) FROM comm_room_enc')->fetchColumn() === $before && $nc->query('SELECT status FROM comm_room_enc WHERE id = ' . (int)$r1['id'])->fetchColumn() === 'visible', 'nichts davon hat etwas geändert');
t(err(fn() => $A('bob', 'room_feed', ['room' => $ENC])) !== '' && err(fn() => $A('ann', 'room_mod', ['room' => $ENC, 'do' => 'queue'])) !== '', 'room_-Aktionen bleiben für 🔒 zu');

// ---------- Melden, Warteschlange ----------
$rep = fn(array $m, int $id, array $x = []) => $x + ['room' => (string)$ENC, 'id' => (string)$id, 'text' => $m['text'], 'ts' => (string)$m['ts'], 'rsig' => $m['rsig'], 'reason' => 'Beleidigung'];
t(has(err(fn() => $A('bob', 'enc_report', $rep($m1, $r1['id']))), 'Eigene'), 'eigene Nachricht nicht meldbar');
t(has(err(fn() => $A('cat', 'enc_report', $rep($m1, $r1['id'], ['text' => 'gefälscht']))), 'Signatur'), 'veränderter Text → nicht bestätigt, ohne unverified abgelehnt');
t(has(err(fn() => $A('cat', 'enc_report', $rep($m1, $r1['id'], ['reason' => '']))), 'Grund'), 'ohne Grund abgelehnt');
t(has(err(fn() => $A('cat', 'enc_report', $rep($m1, $r1['id']), ['preview' => 5])), 'Ansicht als Rolle'), 'Melden nie in „Ansicht als Rolle“');
$x = $A('cat', 'enc_report', $rep($m1, $r1['id'], ['text' => str_replace("\n", "\r\n", $m1['text'])]));
t($x['verified'] === true && $nc->query('SELECT plaintext FROM comm_room_enc_reports WHERE enc_id = ' . (int)$r1['id'])->fetchColumn() === $m1['text'], 'mehrzeilig aus einem Formular (CRLF) → Signatur bestätigt, Text wie signiert');
$x = $A('cat', 'enc_report', $rep($m2, $r2['id'], ['text' => 'so nie gesagt', 'unverified' => '1']));
t($x['unverified'] === true && $x['verified'] === false, '„nicht bestätigt“ mit unverified=1');
t(err(fn() => $A('cat', 'enc_queue', ['room' => $ENC])) !== '' && err(fn() => $A('cat', 'enc_done', ['room' => $ENC, 'report' => '1'])) !== '', 'Warteschlange/Erledigen ohne Moderations-Recht abgelehnt');
t(has(err(fn() => $A('ann', 'enc_queue', ['room' => $ENC], ['preview' => 5])), 'Ansicht als Rolle'), 'keine Moderation in „Ansicht als Rolle“');
$Q = $A('ann', 'enc_queue', ['room' => $ENC]);
t(count($Q['reports']) === 2 && $Q['hidden'] === 0 && $Q['reports'][0]['verified'] === true && $Q['reports'][1]['unverified'] === true && str_starts_with($Q['reports'][1]['plaintext'], ER_NOTICE)
    && array_column($Q['reports'], 'author') === [$PUB('bob'), $PUB('vic')] && no_uid($Q), 'Warteschlange: auch nicht bestätigte (gekennzeichnet), Kennungen öffentlich');
$A('ann', 'enc_done', ['room' => $ENC, 'report' => (string)$Q['reports'][1]['id']]);
t(count($A('ann', 'enc_queue', ['room' => $ENC])['reports']) === 1, 'Meldung erledigt');

// ---------- Anheften ----------
t(has(err(fn() => $A('cat', 'enc_pin', ['room' => $ENC, 'id' => $r1['id']])), 'Anheften'), 'Anheften ohne Recht abgelehnt');
t(has(err(fn() => $A('ann', 'enc_pin', ['room' => $ENC, 'id' => $r1['id']], ['preview' => 5])), 'Ansicht als Rolle'), 'Anheften nie in „Ansicht als Rolle“');
$A('ann', 'enc_pin', ['room' => $ENC, 'id' => (string)$r1['id']]);
$P = $A('cat', 'enc_pins', ['room' => $ENC]);
t($P['encrypted'] === true && array_column($P['items'], 'id') === [$r1['id']] && $P['items'][0]['author'] === $PUB('bob') && no_uid($P), 'Angeheftetes lesen (Chiffretext)');
$A('ann', 'enc_unpin', ['room' => $ENC, 'id' => (string)$r1['id']]);
t($A('cat', 'enc_pins', ['room' => $ENC])['items'] === [], 'gelöst');

// ---------- Löschen ----------
t(has(err(fn() => $A('cat', 'enc_delete', ['room' => $ENC, 'id' => $r1['id']])), 'Nur eigene'), 'fremde Nachricht ohne Recht nicht löschbar');
t(has(err(fn() => $A('bob', 'enc_delete', ['room' => $ENC, 'id' => $r1['id']], ['preview' => 5])), 'Ansicht als Rolle'), 'Löschen nie in „Ansicht als Rolle“');
$A('ann', 'enc_delete', ['room' => $ENC, 'id' => (string)$r2['id']]);
$h = array_column($A('bob', 'enc_history', ['room' => $ENC])['items'], null, 'id')[$r2['id']];
t($h['deleted'] === true && $h['env'] === null, 'Moderation löscht: Grabstein ohne Chiffretext');

// ---------- Sanktionen ----------
$san = fn(string $k, array $x, array $extra = []) => $A($k, 'enc_sanction', ['room' => (string)$ENC] + $x, $extra);
t(err(fn() => $san('cat', ['do' => 'timeout', 'vrc_id' => $PUB('bob')])) !== '', 'Auszeit ohne Recht abgelehnt');
foreach (['approve', 'slow', 'queue', 'delete', 'report_done', ''] as $do) t(has(err(fn() => $san('ann', ['do' => $do, 'vrc_id' => $PUB('bob'), 'id' => $r1['id']])), 'Unbekannte Aktion'), "enc_sanction nur mit Positivliste: „{$do}“ abgelehnt");
t(has(err(fn() => $san('ann', ['do' => 'ban', 'vrc_id' => $PUB('bob')], ['preview' => 5])), 'Ansicht als Rolle'), 'Sanktion nie in „Ansicht als Rolle“');
$nc->prepare("INSERT INTO comm_room_enc (room_id, author, device, mid, env, size, created, status) VALUES (?, ?, 'd', '0123456789abcdef', '{}', 1, ?, 'visible')")->execute([$TXT, $gn('dan'), time()]);
$foreign = (int)$nc->lastInsertId();
t(err(fn() => $san('ann', ['do' => 'ban', 'id' => (string)$foreign])) !== '' && (int)rm_sanction($SID, $gn('dan'))['banned'] === 0, 'Ziel über eine Nachricht aus einem anderen Kanal → nichts');
$san('ann', ['do' => 'timeout', 'vrc_id' => $PUB('bob'), 'minutes' => '5']);
t(has(err(fn() => $A('bob', 'enc_send', $mk('bob', 'x')['body'])), 'Auszeit') && $A('bob', 'enc_members', ['room' => $ENC])['access']['write'] === false, 'Auszeit: lesen ja, schreiben nein');
$q = $A('ann', 'enc_queue', ['room' => $ENC]);
t(in_array($PUB('bob'), array_column($q['sanctions'], 'vrc_id'), true) && no_uid($q), 'Sanktionen in der Warteschlange, öffentliche Kennung');
$san('ann', ['do' => 'ban', 'vrc_id' => $PUB('bob')]);
t($denied('bob', $ENC) === [], 'gesperrt: jede enc_-Aktion abgelehnt');
t(has(err(fn() => $A('bob', 'enc_history', ['room' => $ENC])), 'gesperrt') && !in_array($PUB('bob'), array_column($A('cat', 'enc_members', ['room' => $ENC])['members'], 'vrc_id'), true)
    && $A('cat', 'enc_members', ['room' => $ENC])['epoch'] !== $M['epoch'], 'gesperrt: aus der Mitgliederliste, neue Epoche');
$san('ann', ['do' => 'unban', 'vrc_id' => $PUB('bob')]);

// ---------- ausgetreten, entfernt ----------
$A('cat', 'room_leave', ['server' => $SID]);
t($denied('cat', $ENC) === [], 'ausgetreten: alles abgelehnt');
$A('cat', 'room_join', ['code' => $code]);
$san('ann', ['do' => 'kick', 'vrc_id' => $PUB('cat')]);
t($denied('cat', $ENC) === [], 'entfernt: alles abgelehnt');
$A('cat', 'room_join', ['code' => $code]);
$nc->prepare('UPDATE nexus_accounts SET banned = 1 WHERE vrc_id = ?')->execute([$gn('cat')]);
t($denied('cat', $ENC) === [] && has(err(fn() => $A('cat', 'enc_members', ['room' => $ENC])), 'gesperrt'), 'Konto in der Community gesperrt: alles abgelehnt');
$nc->prepare('UPDATE nexus_accounts SET banned = 0 WHERE vrc_id = ?')->execute([$gn('cat')]);
$db->prepare("UPDATE cs_members SET joined = ? WHERE space_id = ? AND user_id = ?")->execute([time() + 60, $SID, $U['cat']]);
t($A('cat', 'enc_history', ['room' => $ENC])['items'] === [], 'Verlauf erst ab Beitritt');

// ---------- VRChat später verbunden: eigene alte Nachrichten ----------
$vBob = $vrcId('b');
vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$U['bob'], $vBob, time()]);
t(gid_who($user('bob'))['vrc_id'] === $vBob, 'bob hat jetzt VRChat verbunden');
$items = array_column($A('bob', 'enc_history', ['room' => $ENC])['items'], null, 'id');
t($items[$r1['id']]['author'] === $PUB('bob') && no_uid($items), 'alte Nachricht behält die alte (öffentliche) Kennung');
t(has(err(fn() => $A('bob', 'enc_report', $rep($m1, $r1['id']))), 'Eigene'), 'alte eigene Nachricht nicht meldbar');
$A('bob', 'enc_delete', ['room' => $ENC, 'id' => (string)$r1['id']]);
t($nc->query('SELECT status FROM comm_room_enc WHERE id = ' . (int)$r1['id'])->fetchColumn() === 'deleted', '… aber löschbar (auch ohne Moderations-Recht)');

// ---------- VRChat-ID wechselt das Konto: fremde Nachrichten bleiben fremd ----------
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$U['bob']]); set_setting('vrc_last_' . $U['bob'], $vBob);   // bob hat getrennt …
vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$U['fay'], $vBob, time()]);   // … die ID gehört jetzt zu fays Konto
$A('fay', 'room_join', ['code' => $code]); $device('fay', $vBob);
$mf = $mk('fay', 'von fay', $A('fay', 'enc_members', ['room' => $ENC])['epoch']); $rf = $A('fay', 'enc_send', $mf['body']);
t(in_array($vBob, nc_person_ids($gn('bob')), true) && gid_who($user('bob'))['vrc_id'] === $gn('bob') && $nc->query('SELECT author FROM comm_room_enc WHERE id = ' . (int)$rf['id'])->fetchColumn() === $vBob, 'Ausgangslage: Nachricht unter der gewechselten VRChat-ID');
t(has(err(fn() => $A('bob', 'enc_delete', ['room' => $ENC, 'id' => (string)$rf['id']])), 'Nur eigene'), 'früheres Konto kann sie nicht löschen');
t(($A('bob', 'enc_report', $rep($mf, (int)$rf['id']))['verified'] ?? false) === true, '… aber melden');
$san('ann', ['do' => 'ban', 'vrc_id' => $PUB('bob')]);
t($denied('bob', $ENC) === [] && $denied('fay', $ENC) === [], 'Sperre wirkt weiter über die gemeinsame VRChat-ID (nie Umgehung durch Wechsel)');
$san('ann', ['do' => 'unban', 'vrc_id' => $PUB('bob')]);
vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$U['fay']]); set_setting('vrc_last_' . $U['fay'], ''); $A('fay', 'room_leave', ['server' => $SID]);
vrc_db()->prepare("INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, '', '', ?)")->execute([$U['bob'], $vBob, time()]);

// ---------- VRChat nur über die App verknüpft (nexus_devices, nicht accounts) ----------
$vGus = $vrcId('d');
nx_account_ensure($vGus, 'Gus', 'Test'); nx_device_token($vGus, 'Test-App'); nx_db()->prepare('UPDATE nexus_devices SET gn_uid = ? WHERE vrc_id = ?')->execute([$U['gus'], $vGus]);
t(gid_who($user('gus'))['vrc_id'] === $vGus && rm_site_uid($vGus) === 0, 'Ausgangslage: nur über die App verknüpft');
$inList = fn(): bool => in_array($vGus, array_column($A('ann', 'enc_members', ['room' => $ENC])['members'], 'vrc_id'), true);
t(!$inList() && $denied('gus', $ENC) === [], 'die Verknüpfung allein gibt keinen Zugriff');
$A('gus', 'room_join', ['code' => $code]);
$seenBy = array_merge(...array_column($A('ann', 'room_members', ['room' => $TXT])['groups'], 'members'));
t($inList() && in_array($vGus, array_column($seenBy, 'vrc_id'), true) && isset($A('gus', 'room_feed', ['room' => $TXT])['items']), 'beitreten mit Code; Mitglied in 🔒- und Text-Kanälen und in der Mitgliederliste sichtbar');
t(err(fn() => $san('gus', ['do' => 'kick', 'vrc_id' => $PUB('vic')])) !== '', 'kein Rang durch die Verknüpfung');
$san('ann', ['do' => 'kick', 'vrc_id' => $vGus]);
t(!$inList() && $denied('gus', $ENC) === [] && err(fn() => $A('gus', 'room_feed', ['room' => $TXT])) !== '', 'entfernen wirkt auch dort');
$A('gus', 'room_join', ['code' => $code]); $san('ann', ['do' => 'ban', 'vrc_id' => $vGus]);
t(!$inList() && $denied('gus', $ENC) === [], 'sperren ebenso');
$san('ann', ['do' => 'unban', 'vrc_id' => $vGus]); $san('ann', ['do' => 'kick', 'vrc_id' => $vGus]);

// ---------- „Ansicht als Rolle“: Text-Kanäle ----------
$pv = ['preview' => 5]; $open = [];
foreach (NW_ROOM_ACTS as $act) { if (in_array($act, NW_ROOM_READ, true)) continue; if (!has(err(fn() => $A('ann', $act, ['room' => $TXT, 'server' => $SID, 'do' => 'queue', 'name' => 'x', 'text' => 'x'], $pv)), 'Ansicht als Rolle')) $open[] = $act; }
t($open === [], '„Ansicht als Rolle“: keine schreibende room_-Aktion, keine Moderation' . ($open ? ' – offen: ' . implode(', ', $open) : ''));
$nc->prepare('DELETE FROM comm_room_seen WHERE room_id = ? AND vrc_id = ?')->execute([$TXT, $VRC['ann']]);
$A('ann', 'room_feed', ['room' => $TXT], $pv);
t(isset($A('ann', 'room_list', [], $pv)['servers']) && (int)$nc->query("SELECT COUNT(*) FROM comm_room_seen WHERE room_id = $TXT AND vrc_id = '" . $VRC['ann'] . "'")->fetchColumn() === 0, '… lesen ja, ohne Anwesenheit zu schreiben');

// ---------- 18+: nie, auch keine Spur ----------
$nc->prepare("UPDATE nexus_accounts SET nsfw_on = 1, age_status = '18+', age_checked = ?, age_until = ? WHERE vrc_id = ?")->execute([time(), time() + 86400, $VRC['ann']]);
$out = json_encode([$A('ann', 'enc_members', ['room' => $ENC]), $A('ann', 'enc_history', ['room' => $ENC]), $A('ann', 'enc_pins', ['room' => $ENC]), $A('ann', 'enc_queue', ['room' => $ENC]), $A('ann', 'room_list', ['e2e' => '1'])], JSON_UNESCAPED_UNICODE);
$out = preg_replace('~(?:[A-Za-z0-9+]|\\\\?/){20,}={0,2}~', '…', $out);   // zufällige Base64-Blöcke (Umschläge, Schlüssel) enthalten sonst gelegentlich „18+“
t(!preg_match('/nsfw|18\+|18plus|adult|rating|🔞/i', $out), 'keine 18+-Spur in den Antworten (auch mit Verified 18+)');

// ---------- Grenze 100: nur gn-Konten ohne Gerät fallen weg ----------
$n0 = count(rm_enc_member_ids(rm_room($ENC)));
for ($i = 1; $i <= RM_ENC_MEMBERS; $i++) $db->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, 'member', 'active', ?)")->execute([$SID, 900000 + $i, time()]);
$ids = rm_enc_member_ids(rm_room($ENC));
$t0 = microtime(true); rm_enc_member_ids(rm_room($ENC)); $q1 = microtime(true) - $t0;
t($q1 < 1.0, 'große Server: Mitgliederliste bleibt schnell (' . round($q1 * 1000) . ' ms)');
t($n0 === 4 && count($ids) === 3 && in_array($VRC['vic'], $ids, true) && in_array($VRC['ann'], $ids, true) && in_array($vBob, $ids, true) && err(fn() => $A('ann', 'enc_members', ['room' => $ENC])) === '', 'über 100: gn ohne Gerät fallen weg, der Kanal bleibt nutzbar');
$db->prepare('DELETE FROM cs_members WHERE space_id = ? AND user_id > 900000')->execute([$SID]);

// ---------- Grenzen: 12 je Minute ----------
$A('eve', 'room_join', ['code' => $code]); $device('eve', $ID['eve']);
$ep = $A('eve', 'enc_members', ['room' => $ENC])['epoch'];
if ((int)date('s') > 45) sleep(61 - (int)date('s'));   // Zähler je Kalenderminute
$sent = 0; $why = '';
for ($i = 0; $i <= RM_RATE_MIN; $i++) { $why = err(fn() => $A('eve', 'enc_send', $mk('eve', 'r', $ep)['body'])); if ($why !== '') break; $sent++; }
t($sent === RM_RATE_MIN && has($why, 'Zu viele Nachrichten'), 'höchstens ' . RM_RATE_MIN . ' Nachrichten je Minute');

t(gce_care() === 0 && gch_fn(GC_CARE[3]) === 'gce_care', 'Aufgabe gccare: Fristen der Meldungen eingehängt');

// ---------- HTTP über community.php: CSRF, Gast, Recht ----------
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo "ok"; exit; }'
    . ' if ($f === "community.php") { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
require_once __DIR__ . '/_csrf.php';
$http = function (string $path, string $jar = '', ?array $post = null, bool $csrf = true) use ($port, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $hdr = ['Accept: application/json', 'Origin: http://127.0.0.1:' . $port];
    if ($jar !== '' && $csrf) $hdr = array_merge($hdr, test_csrf_hdr($tmp . '/' . $jar));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $hdr];
    if ($jar !== '') { $o[CURLOPT_COOKIEJAR] = $tmp . '/' . $jar; $o[CURLOPT_COOKIEFILE] = $tmp . '/' . $jar; }
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = $post; }   // multipart wie FormData im Browser
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return [$code, $r];
};
[$c0, $b0] = $http('/community.php', '', ['act' => 'enc_members', 'room' => $ENC]);
t(in_array($c0, [302, 403], true) && !str_contains($b0, 'epoch'), 'HTTP: Gast → abgewiesen');
$http('/__login?uid=' . $U['vic'], 'jv');
$M2 = $A('vic', 'enc_members', ['room' => $ENC]);
$m3 = $mk('vic', 'per HTTP', $M2['epoch']);
$count = fn() => (string)$nc->query('SELECT COUNT(*) FROM comm_room_enc')->fetchColumn();
$before = $count();
[$c1] = $http('/community.php', 'jv', ['act' => 'enc_send'] + $m3['body'], false);
[$c1b] = $http('/community.php', 'jv', ['act' => 'enc_members', 'room' => $ENC], false);
t($c1 === 403 && $c1b === 403 && $count() === $before, 'HTTP: ohne CSRF-Token → 403, nichts gespeichert');
[$c2, $b2] = $http('/community.php', 'jv', ['act' => 'enc_send'] + $m3['body']);
$id3 = (int)(json_decode($b2, true)['id'] ?? 0);
t($c2 === 200 && $id3 > 0, 'HTTP: mit Sitzung + CSRF gesendet (multipart)');
[$c3, $b3] = $http('/community.php', 'jv', ['act' => 'enc_history', 'room' => $ENC]);
t($c3 === 200 && str_contains($b3, json_encode($m3['env']['c'])) && no_uid((array)json_decode($b3, true)), 'HTTP: Verlauf mit Umschlag, keine Konto-Nummern');
[$c4, $b4] = $http('/community.php', 'jv', ['act' => 'enc_send', 'epoch' => 'alt'] + $m3['body']);
t($c4 === 400 && str_contains((string)(json_decode($b4, true)['error'] ?? ''), '(epoch)'), 'HTTP: „(epoch)“ wörtlich im Fehlertext');
$http('/__login?uid=' . $U['nob'], 'jn');
[$c5] = $http('/community.php', 'jn', ['act' => 'enc_members', 'room' => $ENC]);
t($c5 === 403, 'HTTP: ohne Recht community.use → 403');
if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }

t(!str_contains((string)@file_get_contents($tmp . '/srv.log'), 'per HTTP') && !preg_match('/error_log|audit\(|nw_log/', (string)file_get_contents($root . '/inc/modules/community_enc.php')), 'community_enc.php protokolliert nichts');
$cols = true; foreach (file($root . '/assets/i18n/site-gc-e6raum.tsv', FILE_IGNORE_NEW_LINES) as $l) if ($l !== '' && !str_starts_with($l, '//') && count(explode("\t", $l)) !== 4) $cols = false;
t($cols, 'i18n: site-gc-e6raum.tsv 4-spaltig');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
