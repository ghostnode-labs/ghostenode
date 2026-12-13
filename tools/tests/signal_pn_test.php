<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests „PN über Signal“ (inc/modules/signalpn.php) – nur Testdaten, nie Signal (die Webseite ruft Signal nie auf).
 *   php tools/tests/signal_pn_test.php   (SQLite im Wegwerf-Ordner; MySQL über tools/ci/my.php)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsg-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/signalpn.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function err(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } }
echo "== Signal-PN (" . (db_is_mysql() ? 'MySQL' : 'SQLite') . ")\n";
$db = site_db();
$tag = bin2hex(random_bytes(3));
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['SgT' . $tag, '#ff8800']); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['SgMod' . $tag, '#38d5e6']); $modRole = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$modRole, 'automod.review']);
$A = auth_create('sga' . $tag, 'Test-Passwort-123!', $role, 'Anna Signal');
$B = auth_create('sgb' . $tag, 'Test-Passwort-123!', $role, 'Bea Signal');
$M = auth_create('sgm' . $tag, 'Test-Passwort-123!', $modRole, 'Mod Signal');
$ub = user_load($B); $um = user_load($M);

// ---- Prüfung
$ok = ['anna.42', 'Anna_X.07', '@anna.42', '_abc.99', 'abc.123456789', 'a1b.10'];
foreach ($ok as $v) t(sg_parse($v) !== null, "gültig: $v");
t(sg_parse('Anna_X.07')['value'] === 'anna_x.07' && sg_parse('anna.42')['url'] === 'https://signal.me/#u/anna.42', 'normalisiert (klein) + Adresse');
t(sg_parse('') === null && sg_parse('   ') === null, 'leer → null (löschen)');
$link = 'https://signal.me/#eu/' . str_repeat('Ab-_9', 8);
t(sg_parse($link)['kind'] === 'link' && sg_parse($link)['url'] === $link, 'signal.me-Link #eu/ gültig');
foreach (['+49 151 2345678', '0151/2345678', '(030) 1234-5678', '4915123456789', 'https://signal.me/#p/+4915123456789', 'signal.me/#p/+49151'] as $v) {
    $m = err(fn() => sg_parse($v));
    t(str_contains($m, 'Telefonnummer'), "Telefonnummer abgelehnt: $v");
}
foreach (['ab.42', '1abc.42', 'anna.1', 'anna.00', 'anna.012', 'anna.1234567890', 'anna', 'an na.42', 'anna.42x', str_repeat('a', 33) . '.42', 'ännä.42', 'http://signal.me/#eu/' . str_repeat('A', 30), 'https://evil.example/#eu/' . str_repeat('A', 30), 'https://signal.me/#eu/short', 'https://signal.me/#eu/' . str_repeat('A', 30) . '"><script>', '<b>x</b>.42'] as $v)
    t(err(fn() => sg_parse($v)) !== '', 'ungültig: ' . substr($v, 0, 40));
t(sg_parse(str_repeat('a', 32) . '.42') !== null, '32 Zeichen erlaubt');

// ---- Speichern / Standard
t(sg_get(me_get($A)['d']) === ['value' => '', 'vis' => 'none'], 'Standard: leer + niemand');
me_profile_save($A, ['slug' => 'sga' . $tag, 'public' => 1, 'signal' => 'anna.42', 'signal_vis' => 'members']);
$g = sg_get(me_get($A)['d']);
t($g['value'] === 'anna.42' && $g['vis'] === 'members', 'gespeichert');
me_profile_save($A, ['slug' => 'sga' . $tag, 'public' => 1, 'signal' => 'anna.42', 'signal_vis' => 'bogus']);
t(sg_get(me_get($A)['d'])['vis'] === 'none', 'unbekannte Sichtbarkeit → niemand');
t(str_contains(err(fn() => me_profile_save($A, ['signal' => '+4915112345678'])), 'Telefonnummer') && sg_get(me_get($A)['d'])['value'] === 'anna.42', 'Nummer beim Speichern abgelehnt, alter Stand bleibt');
me_profile_save($A, ['slug' => 'sga' . $tag, 'public' => 1, 'bio' => 'x']);
t(sg_get(me_get($A)['d'])['value'] === 'anna.42', 'Formular ohne Signal-Feld lässt den Stand');

// ---- Sichtbarkeit
$d = me_get($A)['d']; $d['signal_vis'] = 'none'; me_put($A, $d);
t(sg_visible($A, $ub) === null && sg_card($A, $ub) === '', 'niemand: auch Mitglieder sehen nichts');
$d['signal_vis'] = 'members'; me_put($A, $d);
t(sg_visible($A, null) === null && sg_card($A, null) === '', 'Gast sieht nie etwas');
t(sg_visible($A, ['id' => 0]) === null, 'Besucher ohne Konto-ID: nichts');
t(sg_visible($A, $ub)['url'] === 'https://signal.me/#u/anna.42', 'angemeldetes Mitglied sieht es');
t(sg_visible($B, $ub) === null, 'leeres Feld → nichts');

// ---- Knopf + Maskierung
$h = sg_card($A, $ub);
t(str_contains($h, 'href="https://signal.me/#u/anna.42"') && str_contains($h, 'target="_blank"') && str_contains($h, 'rel="noopener noreferrer"') && str_contains($h, '✉️ PN über Signal'), 'Knopf: Link, target, rel');
t(str_contains($h, 'US-Anbieter (CLOUD Act)') && str_contains($h, 'freiwillig'), 'Hinweis CLOUD Act');
t(!str_contains($h, 'GhostChat'), 'ohne GhostChat-Dienst kein GhostChat-Knopf (Haken false)');
// Altlast mit Skript im Feld wird nie ausgegeben
$d = me_get($A)['d']; $d['signal'] = '"><script>alert(1)</script>'; me_put($A, $d);
t(sg_card($A, $ub) === '' && !str_contains(json_encode(sg_get(me_get($A)['d'])), 'script'), 'manipulierter Eintrag wird nie angezeigt');
$d['signal'] = 'anna.42'; me_put($A, $d);

// ---- Bann / inaktiv
$ban = sg_hidden_account($A);
t($ban === false, 'aktives Konto nicht versteckt');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$A]);
t(sg_visible($A, $ub) === null, 'inaktives Konto: versteckt');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$A]);
require_once __DIR__ . '/../../inc/modules/bans.php';
$db->prepare('INSERT INTO roles (name, color) VALUES (?, ?)')->execute(['SgBan' . $tag, '#ff0000']); $banRole = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$banRole, 'bans.manage']);
$K = auth_create('sgk' . $tag, 'Test-Passwort-123!', $banRole, 'Ban Signal');
ban_create(user_load($K), ['who' => '#' . $A, 'reason' => 'Test Grund Signal']);
t(ban_user_banned($A) && sg_visible($A, $ub) === null && sg_card($A, $ub) === '', 'gebanntes Konto: Signal versteckt');

// ---- Moderation
t(str_contains(err(fn() => sg_mod_clear($A, $ub)), 'Recht'), 'ohne Recht kein Leeren');
$before = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Signal-Feld geleert (Moderation)'")->fetchColumn();
t(sg_mod_clear($A, $um, 'Beleidigung') !== '' && empty(me_get($A)['d']['signal']) && sg_get(me_get($A)['d'])['vis'] === 'none', 'Moderation leert Feld + Sichtbarkeit');
$after = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Signal-Feld geleert (Moderation)'")->fetchColumn();
t($after === $before + 1, 'Audit-Eintrag geschrieben');
t(err(fn() => sg_mod_clear($A, $um)) !== '', 'zweites Leeren: nichts mehr da');
t(sg_visible($A, $ub) === null, 'nach Leeren nichts sichtbar');
// öffentliche Profildaten enthalten nie Signal
me_profile_save($B, ['slug' => 'sgb' . $tag, 'public' => 1, 'bio' => 'hi', 'signal' => 'bea.77', 'signal_vis' => 'members']);
$pub = me_public('sgb' . $tag);
t($pub !== null && !str_contains(json_encode($pub), 'bea.77') && !str_contains(json_encode($pub), 'signal'), 'me_public gibt Signal nie heraus');
t(sg_ghostchat_available() === false, 'GhostChat-Haken liefert false');
echo "\n$n Prüfungen, $fails Fehler\n";
exit($fails ? 1 : 0);
