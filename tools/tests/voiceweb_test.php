<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für GhostVoice Web auf der Webseite (inc/modules/voiceweb.php, api.php?r=voice/web/*, Karte in community.php) – nur Testkonten
 * und zufällige Test-Schlüssel. Ausstellung, Ablauf, Bindung (Konto/Kanal/Brücke), Wiederverwendung, gesperrte Konten, Not-Aus, Wartung,
 * Einlösen über HTTP mit Signatur (eingebauter PHP-Server auf 127.0.0.1). Keine Brücke, kein Mumble-Server, kein Netz.
 *   php tools/tests/voiceweb_test.php            (SQLite im Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/voiceweb_test.php   (MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnvoiceweb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$AUTH = 'test-auth-' . bin2hex(random_bytes(24));
$SYNC = 'test-sync-' . bin2hex(random_bytes(24));
$WTOK = 'test-wtok-' . bin2hex(random_bytes(24));
$WRED = 'test-wred-' . bin2hex(random_bytes(24));
$HOST = 'voice.test.invalid';
$URL = 'wss://voiceweb.test.invalid/ws';
$AUD = 'voiceweb.test.invalid';
foreach (['GN_VOICE_AUTH_SECRET', 'GN_VOICE_SYNC_SECRET', 'GN_VOICE_HOST', 'GN_VOICEWEB_TOKEN_SECRET', 'GN_VOICEWEB_REDEEM_SECRET', 'GN_VOICEWEB_URL'] as $k) putenv($k);
putenv('GN_VOICE_KEYS_FILE=' . $tmp . '/none.json'); putenv('GN_VOICEWEB_KEYS_FILE=' . $tmp . '/voiceweb.json');
ob_start();
require __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/voiceweb.php';
require_once __DIR__ . '/../../inc/modules/bans.php';
require_once __DIR__ . '/../../inc/admin/voice_tab.php';
ob_end_flush();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): array { try { $f(); } catch (WaError $e) { return [$e->status, $e->getMessage()]; } catch (Throwable $e) { return [-1, get_class($e) . ': ' . $e->getMessage()]; } return [0, '']; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();

// ---------- Schema, Einrichtung, Geheimnisse ----------
vw_schema();
t(in_array('voiceweb_tokens', db_tables($db), true) && setting('voiceweb_schema') === VW_SCHEMA, 'Tabelle voiceweb_tokens angelegt (' . $engine . ')');
$cols = db_columns($db, 'voiceweb_tokens');
t(!array_diff(['jti_hash', 'user_id', 'channel_id', 'expires', 'used'], $cols) && !in_array('token', $cols, true), 'voiceweb_tokens: nur Hash, Konto, Kanal, Ablauf, einmalig – keine Token-Spalte');
t(!vw_ready(), 'ohne Adresse/Schlüssel: nicht eingerichtet');
putenv('GN_VOICEWEB_URL=' . $URL); putenv('GN_VOICEWEB_TOKEN_SECRET=' . $WTOK); putenv('GN_VOICEWEB_REDEEM_SECRET=' . $WTOK);
t(!vw_ready(), 'gleicher Schlüssel für Token und Einlösen → nicht eingerichtet');
putenv('GN_VOICEWEB_REDEEM_SECRET=zu-kurz');
t(!vw_ready(), 'zu kurzer Schlüssel gilt als fehlend');
putenv('GN_VOICEWEB_REDEEM_SECRET=' . $WRED);
t(vw_ready() && vw_url() === $URL && vw_aud() === $AUD, 'eingerichtet: Adresse + aud aus der Umgebung');
putenv('GN_VOICEWEB_URL=ws://unsicher.example/ws'); t(vw_url() === '' && !vw_ready(), 'nur wss:// (kein unverschlüsseltes ws://)');
putenv('GN_VOICEWEB_URL=' . $URL);
putenv('GN_VOICE_AUTH_SECRET=' . $AUTH); putenv('GN_VOICE_SYNC_SECRET=' . $SYNC); putenv('GN_VOICE_HOST=' . $HOST);
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/voiceweb.php');
t(!preg_match('/_secret[\'"]?\s*=>\s*[\'"][^\'"]{8,}/', $src) && !str_contains($src, "set_setting('voiceweb_secret"), 'keine Schlüssel im Code oder in den Einstellungen');

// ---------- Testkonten + Kanal ----------
$mkrole = function (string $name, array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . bin2hex(random_bytes(2))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rUse = $mkrole('VwUse', ['community.use']); $rNo = $mkrole('VwNo', ['vrcx.access']); $rAdm = $mkrole('VwAdm', ['community.use', 'admin.access']);
$sfx = bin2hex(random_bytes(3));
$U = [];
foreach (['plain' => $rUse, 'noperm' => $rNo, 'banned' => $rUse, 'inactive' => $rUse, 'admin' => $rAdm, 'later' => $rUse] as $k => $role) $U[$k] = auth_create('vw' . $k . $sfx, 'Test-Passwort-123!', $role, 'Vw ' . ucfirst($k));
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['inactive']]);
$ban = function (int $uid) use ($db) {
    $db->prepare("INSERT INTO bans (user_id, label, kind, state, created) VALUES (?, 'Test', 'perm', 'active', ?)")->execute([$uid, time()]);
    $db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([(int)$db->lastInsertId(), (string)$uid, time()]);
};
$ban($U['banned']);
$L = fn(string $k) => user_load($U[$k]);
vo_auto_sync();
$lobby = null; foreach (vo_channels_all(false) as $c) if ($c['kind'] === 'public' && $c['ref'] === 'lobby') $lobby = $c;
t($lobby !== null, 'allgemeiner Kanal „GhostNode“ vorhanden');
t(err(fn() => vw_issue($L('plain')))[0] === 503, 'Kanal noch ohne Mumble-ID (Authenticator hat ihn nicht angelegt) → 503');
$db->prepare('UPDATE voice_channels SET mumble_id = 42 WHERE id = ?')->execute([$lobby['id']]);

// ---------- Ausstellen ----------
$r = vw_issue($L('plain'));
$p = vw_token_verify($r['token'], $WTOK, $AUD);
t($r['url'] === $URL && is_array($p) && $p['uid'] === $U['plain'] && $p['ch'] === (int)$lobby['id'] && $p['mch'] === 42 && $p['aud'] === $AUD, 'Token: an Konto, Kanal (Webseite + Mumble) und Brücke gebunden');
t($p['exp'] - $p['iat'] === VW_TTL && VW_TTL <= 120 && $r['expires'] === $p['exp'], 'Token kurzlebig (' . VW_TTL . ' s)');
t($r['channel']['name'] === $lobby['name'] && !isset($r['password']) && !str_contains(json_encode($r), 'gnv1'), 'Browser bekommt nur gnw1 + Kanalname – nie ein Mumble-Token');
$row = $db->query("SELECT * FROM voiceweb_tokens WHERE user_id = " . (int)$U['plain'])->fetch(PDO::FETCH_ASSOC);
t($row && $row['jti_hash'] === hash('sha256', $p['jti']) && (int)$row['used'] === 0, 'nur SHA-256 der jti gespeichert, offen');
t(vw_token_verify($r['token'], $WTOK, $AUD, $p['exp'] + 1) === null, 'abgelaufen → ungültig');
t(vw_token_verify($r['token'], $WTOK, 'andere.test.invalid') === null, 'anderer Empfänger (Brücke) → ungültig');
t(vw_token_verify($r['token'], $WRED, $AUD) === null, 'anderer Schlüssel → ungültig');
[$hd, $pl, $mac] = explode('.', $r['token']);
$forged = 'gnw1.' . vo_b64u(json_encode(['uid' => $U['admin']] + $p)) . '.' . $mac;
t(vw_token_verify($forged, $WTOK, $AUD) === null, 'Konto im Token geändert → Signatur passt nicht');
t(vw_token_verify('gnv1.' . $pl . '.' . $mac, $WTOK, $AUD) === null, 'Mumble-Format (gnv1) wird nicht als Browser-Token angenommen');

// ---------- Gesperrte Konten, Rechte, Not-Aus, Wartung ----------
t(err(fn() => vw_issue($L('noperm'))) === [403, 'Dafür fehlt dir das Recht „GhostCommunity“.'], 'ohne Recht community.use → 403');
t(err(fn() => vw_issue($L('banned')))[0] === 403, 'gebanntes Konto → 403');
t(err(fn() => vw_issue($L('inactive')))[0] === 403, 'deaktiviertes Konto → 403');
t(err(fn() => vw_issue(['id' => 0]))[0] === 403, 'ohne Konto → 403');
set_setting('discord_nsfw_off', '1');
t(str_contains(err(fn() => vw_issue($L('plain')))[1], 'Not-Aus'), 'Not-Aus der Webseite → kein Zugang');
t(str_contains(err(fn() => vw_issue($L('admin')))[1], 'Not-Aus'), 'Not-Aus gilt auch für Admins');
set_setting('discord_nsfw_off', '0');
set_setting('maintenance', '1');
t(str_contains(err(fn() => vw_issue($L('plain')))[1], 'Wartung'), 'Wartung → kein Zugang');
t(err(fn() => vw_issue($L('admin')))[0] === 0, 'Wartung: Admins (admin.access) kommen wie auf der Seite weiter');
set_setting('maintenance', '0');
vo_set(['enabled' => '0']); t(err(fn() => vw_issue($L('plain')))[0] === 403, 'Sprachräume ausgeschaltet → kein Zugang'); vo_set(['enabled' => '1']);
set_setting('voiceweb_enabled', '0'); t(err(fn() => vw_issue($L('plain')))[0] === 403, 'Sprachraum im Browser ausgeschaltet → kein Zugang'); set_setting('voiceweb_enabled', '1');
// 18+ nie: ein 18+-Kanal als Web-Kanal wird abgelehnt (auch für Admins)
$adultId = vo_channel_save(['name' => 'Velvet', 'kind' => 'manual', 'adult' => 1, 'see' => ['gn_user']]);
$db->prepare('UPDATE voice_channels SET mumble_id = 77 WHERE id = ?')->execute([$adultId]);
set_setting('voiceweb_channel', (string)$adultId);
t(err(fn() => vw_issue($L('admin')))[0] === 403, '18+-Kanal ist im Browser nie erlaubt');
$clubOnly = vo_channel_save(['name' => 'Nur Club', 'kind' => 'manual', 'see' => ['gn_club_999']]);
$db->prepare('UPDATE voice_channels SET mumble_id = 78 WHERE id = ?')->execute([$clubOnly]);
set_setting('voiceweb_channel', (string)$clubOnly);
t(err(fn() => vw_issue($L('plain'))) === [403, 'Für diesen Kanal fehlt dir der Zugang.'], 'Kanal, den das Konto nicht sehen darf → 403 (gleiche Regeln wie die ACL)');
set_setting('voiceweb_channel', '0');
// Rate-Limit je Konto
$codes = []; for ($i = 0; $i < 12; $i++) $codes[] = err(fn() => vw_issue($L('later')))[0];
t(in_array(429, $codes, true) && $codes[0] === 0, 'Rate-Limit je Konto (10/min) → 429');

// ---------- Einlösen (Funktion) ----------
$rd = vw_redeem(['token' => $r['token']]);
t($rd['ok'] === true && $rd['uid'] === $U['plain'] && $rd['mumble_channel'] === 42 && $rd['channel_name'] === $lobby['name'], 'Einlösen: Konto + Mumble-Kanal');
$gp = vo_token_verify($rd['password'], $AUTH, $HOST);
t(is_array($gp) && $gp['uid'] === $U['plain'] && in_array('gn_user', $gp['groups'], true) && $rd['username'] === vo_login_name($L('plain')), 'Einlösen: normales gnv1 (Authenticator prüft wie bei der App)');
t(err(fn() => vw_redeem(['token' => $r['token']]))[0] === 403, 'Wiederverwendung → 403');
$rowU = $db->query("SELECT used FROM voiceweb_tokens WHERE jti_hash = " . $db->quote(hash('sha256', $p['jti'])))->fetchColumn();
t((int)$rowU === 1, 'Token in der Datenbank als benutzt markiert');
// abgelaufen (Datenbank-Zeile UND Token alt)
$old = vw_token_make(['v' => 1, 'uid' => $U['plain'], 'ch' => (int)$lobby['id'], 'mch' => 42, 'iat' => time() - 200, 'exp' => time() - 140, 'jti' => 'alt' . bin2hex(random_bytes(8)), 'aud' => $AUD], $WTOK);
t(err(fn() => vw_redeem(['token' => $old]))[0] === 403, 'abgelaufenes Token → 403');
// gültig signiert, aber nie ausgestellt (keine Zeile) → abgelehnt
$ghost = vw_token_make(['v' => 1, 'uid' => $U['plain'], 'ch' => (int)$lobby['id'], 'mch' => 42, 'iat' => time(), 'exp' => time() + 60, 'jti' => 'nie' . bin2hex(random_bytes(8)), 'aud' => $AUD], $WTOK);
t(err(fn() => vw_redeem(['token' => $ghost]))[0] === 403, 'nie ausgestelltes Token (keine Zeile) → 403');
// nach dem Ausstellen gesperrt → beim Einlösen erneut geprüft
$r2 = vw_issue($L('admin'));
$ban($U['admin']);
t(err(fn() => vw_redeem(['token' => $r2['token']]))[0] === 403, 'nach dem Ausstellen gebannt → Einlösen abgelehnt (erneute Prüfung)');
// Not-Aus zwischen Ausstellen und Einlösen
$db->exec("DELETE FROM ban_links WHERE value = '" . (int)$U['admin'] . "'");
$r3 = vw_issue($L('admin'));
set_setting('discord_nsfw_off', '1');
t(str_contains(err(fn() => vw_redeem(['token' => $r3['token']]))[1], 'Not-Aus'), 'Not-Aus zwischen Ausstellen und Einlösen → abgelehnt');
set_setting('discord_nsfw_off', '0');
// Kanal geändert
$r4 = vw_issue($L('admin'));
$db->prepare('UPDATE voice_channels SET mumble_id = 43 WHERE id = ?')->execute([$lobby['id']]);
t(err(fn() => vw_redeem(['token' => $r4['token']]))[0] === 409, 'Mumble-Kanal geändert → 409');
$db->prepare('UPDATE voice_channels SET mumble_id = 42 WHERE id = ?')->execute([$lobby['id']]);
// Bann widerruft offene Browser-Tokens
$r5 = vw_issue($L('admin'));
$nrev = vw_tokens_revoke_open($U['admin']);   // r5 + das offene Token aus dem Wartungs-Test
t($nrev === 2 && err(fn() => vw_redeem(['token' => $r5['token']]))[0] === 403, 'offene Tokens widerrufen (Bann) → Einlösen abgelehnt');
$bsrc = (string)file_get_contents(__DIR__ . '/../../inc/modules/bans.php');
t(str_contains($bsrc, 'vw_tokens_revoke_open($uid)'), 'Bann ruft vw_tokens_revoke_open auf');

// ---------- Etappe 4: Kanalbaum, Kanalwahl, Admin-Karte ----------
$U['p2'] = auth_create('vwp2' . $sfx, 'Test-Passwort-123!', $rUse, 'Vw P2'); $P2 = user_load($U['p2']);
$roomA = vo_channel_save(['name' => 'Raum A', 'kind' => 'manual', 'see' => ['gn_user']]);
$roomB = vo_channel_save(['name' => 'Raum B', 'kind' => 'manual', 'see' => ['gn_user'], 'parent' => $roomA]);
$roomNo = vo_channel_save(['name' => 'Noch nicht angelegt', 'kind' => 'manual', 'see' => ['gn_user']]);
$roomOld = vo_channel_save(['name' => 'Alt', 'kind' => 'manual', 'see' => ['gn_user']]);
$adultKid = vo_channel_save(['name' => 'Kind von 18+', 'kind' => 'manual', 'see' => ['gn_user'], 'parent' => $adultId]);
$db->prepare('UPDATE voice_channels SET mumble_id = 50 WHERE id = ?')->execute([$roomA]);
$db->prepare('UPDATE voice_channels SET mumble_id = 51 WHERE id = ?')->execute([$roomB]);
$db->prepare('UPDATE voice_channels SET mumble_id = 52, archived = 1 WHERE id = ?')->execute([$roomOld]);
$db->prepare('UPDATE voice_channels SET mumble_id = 53 WHERE id = ?')->execute([$adultKid]);
$db->prepare('UPDATE voice_channels SET mumble_id = -1 WHERE id = ?')->execute([$roomNo]);
$lst = vw_channels($P2);
$ids = array_column($lst['channels'], 'id');
t(in_array((int)$lobby['id'], $ids, true) && in_array($roomA, $ids, true) && in_array($roomB, $ids, true), 'Kanalliste: freigegebene Kanäle (inkl. Unterkanal)');
t(!in_array($adultId, $ids, true) && !in_array($adultKid, $ids, true), 'Kanalliste: nie 18+ (auch nicht der Unterkanal eines 18+-Kanals)');
t(!in_array($clubOnly, $ids, true) && !in_array($roomOld, $ids, true) && !in_array($roomNo, $ids, true), 'Kanalliste: nichts ohne Zugang, nichts archiviertes, nichts ohne Mumble-ID');
$byId = array_column($lst['channels'], null, 'id');
t($byId[$roomB]['parent'] === $roomA && $lst['default'] === (int)$lobby['id'] && $byId[(int)$lobby['id']]['default'] === true, 'Kanalliste: Eltern + Standardkanal markiert');
t(!str_contains(json_encode($lst), 'mumble') && !preg_match('/gnw1|gnv1/', json_encode($lst)), 'Kanalliste: keine Mumble-IDs, keine Token');
$la = array_column(vw_channels($L('admin'))['channels'], 'id');
t(!in_array($adultId, $la, true) && !in_array($clubOnly, $la, true), 'Kanalliste gilt für Admins genauso (eigene Sicht, nie 18+)');
t(err(fn() => vw_channels($L('noperm')))[0] === 403 && err(fn() => vw_channels($L('banned')))[0] === 403, 'Kanalliste: ohne Recht / gebannt → 403');
set_setting('discord_nsfw_off', '1'); t(err(fn() => vw_channels($P2))[0] === 403, 'Kanalliste: Not-Aus → 403'); set_setting('discord_nsfw_off', '0');
// Kanalwahl beim Ausstellen
$rc = vw_issue($P2, $roomA);
$pc = vw_token_verify($rc['token'], $WTOK, $AUD);
t($pc['ch'] === $roomA && $pc['mch'] === 50 && $rc['channel']['name'] === 'Raum A', 'Ausstellen mit Kanal: Token für den gewählten Kanal');
t(err(fn() => vw_issue($P2, $adultId)) === [403, 'Für diesen Kanal fehlt dir der Zugang.'] && err(fn() => vw_issue($L('admin'), $adultKid))[0] === 403, 'gewählter 18+-Kanal (auch geerbt) → 403; ohne Sicht dieselbe Antwort wie „kein Zugang“ (verrät nicht, dass er 18+ ist)');
t(err(fn() => vw_issue($P2, $clubOnly)) === [403, 'Für diesen Kanal fehlt dir der Zugang.'], 'gewählter Kanal ohne Zugang → 403');
t(err(fn() => vw_issue($P2, $roomOld))[0] === 404 && err(fn() => vw_issue($P2, 999999))[0] === 404, 'archivierter/unbekannter Kanal → 404');
t(err(fn() => vw_issue($P2, $roomNo))[0] === 503, 'Kanal ohne Mumble-ID → 503');
t(vw_token_verify(vw_issue($P2, 0)['token'], $WTOK, $AUD)['ch'] === (int)$lobby['id'], 'Kanal 0 → Standardkanal wie bisher');
$rd2 = vw_redeem(['token' => $rc['token']]);
t($rd2['mumble_channel'] === 50 && $rd2['channel_name'] === 'Raum A', 'Einlösen: genau der gewählte Kanal');
$rc2 = vw_issue($P2, $roomA);
$db->prepare('UPDATE voice_channels SET adult = 1 WHERE id = ?')->execute([$roomA]);
t(err(fn() => vw_redeem(['token' => $rc2['token']]))[0] === 403, 'Kanal nach dem Ausstellen auf 18+ gestellt → Einlösen abgelehnt');
$db->prepare('UPDATE voice_channels SET adult = 0 WHERE id = ?')->execute([$roomA]);
// Admin-Karte
t(in_array('vo_web_save', VO_ADMIN_ACTIONS, true), 'Admin: Aktion vo_web_save läuft über VO_ADMIN_ACTIONS (guard_post mit Recht voice.admin)');
t(str_contains(admin_voice_post('vo_web_save', ['voiceweb_channel' => (string)$roomA]), 'gespeichert') && setting('voiceweb_channel') === (string)$roomA && setting('voiceweb_enabled') === '0', 'Admin: Schalter aus (Häkchen fehlt) + Standardkanal gespeichert');
t(setting('voiceweb_enabled') === '0' && err(fn() => vw_issue($P2))[0] === 403, 'Admin: aus → keine neuen Browser-Zugänge');
admin_voice_post('vo_web_save', ['voiceweb_enabled' => '1', 'voiceweb_channel' => (string)$roomB]);
t(setting('voiceweb_enabled') === '1' && vw_token_verify(vw_issue($P2)['token'], $WTOK, $AUD)['ch'] === $roomB, 'Admin: an + Standardkanal wird ohne Auswahl benutzt');
$thr = function (callable $f): string { try { $f(); } catch (InvalidArgumentException $e) { return $e->getMessage(); } return ''; };
t($thr(fn() => admin_voice_post('vo_web_save', ['voiceweb_channel' => (string)$adultId])) !== '' && $thr(fn() => admin_voice_post('vo_web_save', ['voiceweb_channel' => (string)$adultKid])) !== '', 'Admin: 18+-Kanal als Standard abgelehnt');
t($thr(fn() => admin_voice_post('vo_web_save', ['voiceweb_channel' => '999999'])) !== '' && $thr(fn() => admin_voice_post('vo_web_save', ['voiceweb_channel' => (string)$roomOld])) !== '', 'Admin: unbekannter/archivierter Kanal abgelehnt');
t(setting('voiceweb_channel') === (string)$roomB, 'Admin: bei Fehler bleibt die alte Einstellung');
$n0 = (int)$db->query("SELECT COUNT(*) FROM voice_audit WHERE action = 'web_settings'")->fetchColumn();
t($n0 >= 2, 'Admin: Änderung im Sprach-Protokoll (voice_audit web_settings)');
set_setting('voiceweb_channel', '0');
ob_start(); admin_voice_view(); $ahtml = ob_get_clean();
t(str_contains($ahtml, 'name="voiceweb_enabled"') && str_contains($ahtml, 'name="voiceweb_channel"') && str_contains($ahtml, 'value="vo_web_save"') && preg_match('#id="vo-vwch".*?</select>#s', $ahtml, $sm) && !str_contains($sm[0], 'Velvet') && str_contains($sm[0], 'Raum A'), 'Admin-Ansicht: Karte „Sprachraum im Browser“, 18+-Kanal nicht in der Auswahl');
$adm = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adm, "array_fill_keys(VO_ADMIN_ACTIONS, 'voice.admin')"), 'admin.php: voice.admin schützt alle Sprach-Aktionen inkl. vo_web_save');
$cp0 = (string)file_get_contents(__DIR__ . '/../../community.php');
t(str_contains($cp0, "'voiceweb_channels'") && str_contains($cp0, 'vw_channels($me)'), 'community.php: Kanalliste nur im POST-Zweig (guard_post, CSRF, Recht community.use)');
$js0 = (string)file_get_contents(__DIR__ . '/../../assets/js/voiceweb.js');
t(str_contains($js0, 'isConfigSupported') && str_contains($js0, 'frameDuration') && str_contains($js0, 'vwDeaf') && str_contains($js0, 'type = \'range\''), 'voiceweb.js: Funktionsprüfung (WebCodecs, 20 ms), Taub, Lautstärke je Person');

// ---------- Prüfung für die Brücke ----------
$ck = vw_check(['uids' => [$U['plain'], $U['banned'], $U['noperm'], 0, -3, 'x']]);
$kicked = array_column($ck['kick'], 'uid');
t($ck['ok'] === true && in_array($U['banned'], $kicked, true) && in_array($U['noperm'], $kicked, true) && !in_array($U['plain'], $kicked, true), 'check: gebannt/ohne Recht → trennen, normales Konto bleibt');
set_setting('discord_nsfw_off', '1');
t(in_array($U['plain'], array_column(vw_check(['uids' => [$U['plain']]])['kick'], 'uid'), true), 'check: Not-Aus → alle trennen');
set_setting('discord_nsfw_off', '0');

// ---------- Protokoll ohne Tokens ----------
$aud = $db->query("SELECT detail FROM voice_audit WHERE action LIKE 'web_%'")->fetchAll(PDO::FETCH_COLUMN);
t(count($aud) > 5 && !preg_grep('/gnw1\.|gnv1\./', $aud), 'Audit (voice_audit, web_*) ohne Tokens');

// ---------- Seite + Browser-Code ----------
$cp = (string)file_get_contents(__DIR__ . '/../../community.php');
t(str_contains($cp, "'voiceweb_token'") && str_contains($cp, 'vw_issue($me, (int)($_POST[\'channel\'] ?? 0))') && str_contains($cp, "guard_post('community.use')"), 'community.php: Token nur über POST mit guard_post (Sitzung, CSRF, Recht community.use)');
t(str_contains($cp, 'microphone=(self)') && str_contains($cp, 'Sprachraum (Test)') && str_contains($cp, 'assets/js/voiceweb.js'), 'community.php: Karte „Sprachraum (Test)“, Mikrofon nur für diese Seite');
$js = (string)file_get_contents(__DIR__ . '/../../assets/js/voiceweb.js');
t(!str_contains($js, 'innerHTML') && !preg_match('/\beval\s*\(|new Function/', $js) && str_contains($js, "t: 'auth', token: t.token") && !preg_match('/new WebSocket\([^)]*token/', $js), 'voiceweb.js: nur textContent, kein eval, Token als erste Nachricht (nie in der Adresse)');
t(strpos($js, 'getUserMedia') > strpos($js, 'function startMic') && !preg_match('/connect\(\)\s*\{[^}]*getUserMedia/s', $js), 'voiceweb.js: Mikrofon erst beim ersten Sprechen (startMic), nicht beim Verbinden');
t(!preg_match('/<script>(?!\s*<\/script>)/', $cp), 'community.php: keine Inline-Skripte');

// ---------- über HTTP: api.php?r=voice/web/redeem|check (signiert, wie die Brücke) ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . '); require "api.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), ['GN_VOICE_AUTH_SECRET' => $AUTH, 'GN_VOICE_SYNC_SECRET' => $SYNC, 'GN_VOICE_HOST' => $HOST, 'GN_VOICE_KEYS_FILE' => $tmp . '/none.json',
    'GN_VOICEWEB_TOKEN_SECRET' => $WTOK, 'GN_VOICEWEB_REDEEM_SECRET' => $WRED, 'GN_VOICEWEB_URL' => $URL, 'GN_VOICEWEB_KEYS_FILE' => $tmp . '/none.json']);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function call(string $r, string $body, array $hdr = []): array {
    global $port;
    $ch = curl_init('http://127.0.0.1:' . $port . '/api.php?r=' . $r);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json', 'Content-Type: application/json'], $hdr)]);
    $raw = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $d = json_decode($raw, true);
    return (is_array($d) ? $d : ['error' => 'kein JSON: ' . substr($raw, 0, 200)]) + ['_code' => $code];
}
$signed = function (string $path, string $body, string $sec, ?int $ts = null) { $ts = (string)($ts ?? time()); return ['X-GN-Voice-Time: ' . $ts, 'X-GN-Voice-Signature: ' . vo_sync_sign($sec, $ts, 'POST', $path, $body)]; };
try {
    $tk = vw_issue($L('plain'))['token'];
    $b = json_encode(['token' => $tk]);
    $x = call('voice/web/redeem', $b); t($x['_code'] === 401, 'HTTP redeem ohne Signatur → 401');
    $x = call('voice/web/redeem', $b, $signed('voice/web/redeem', $b, $SYNC)); t($x['_code'] === 401, 'HTTP redeem mit dem Voice-Abgleich-Schlüssel → 401 (eigener Schlüssel)');
    $x = call('voice/web/redeem', $b, $signed('voice/web/redeem', $b, $WRED, time() - 3600)); t($x['_code'] === 401, 'HTTP redeem mit alter Zeit → 401');
    $x = call('voice/web/redeem', $b, $signed('voice/web/check', $b, $WRED)); t($x['_code'] === 401, 'HTTP redeem mit Signatur für einen anderen Pfad → 401');
    $x = call('voice/web/redeem', $b, $signed('voice/web/redeem', $b, $WRED));
    t($x['_code'] === 200 && $x['ok'] === true && $x['uid'] === $U['plain'] && str_starts_with((string)$x['password'], 'gnv1.') && $x['mumble_channel'] === 42, 'HTTP redeem signiert → gnv1 für die Brücke');
    $x = call('voice/web/redeem', $b, $signed('voice/web/redeem', $b, $WRED)); t($x['_code'] === 403, 'HTTP redeem zweimal → 403');
    $cb = json_encode(['uids' => [$U['plain'], $U['banned']]]);
    $x = call('voice/web/check', $cb, $signed('voice/web/check', $cb, $WRED));
    t($x['_code'] === 200 && array_column($x['kick'], 'uid') === [$U['banned']], 'HTTP check signiert → nur das gebannte Konto trennen');
    $x = call('voice/web/nix', $cb, $signed('voice/web/nix', $cb, $WRED)); t($x['_code'] === 404, 'HTTP unbekannter Pfad → 404');
    $log = (string)@file_get_contents($tmp . '/srv.log');
    t(!str_contains($log, 'gnw1.') && !str_contains($log, 'gnv1.') && !str_contains($log, $WRED), 'Server-Protokoll ohne Tokens/Schlüssel');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
