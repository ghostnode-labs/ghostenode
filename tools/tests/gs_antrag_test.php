<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: Anträge für Gameserver und mehr Speicher (inc/modules/gsantrag.php, inc/admin/gsantrag_tab.php, Mein Bereich, Panel-Abgleich über
 * inc/modules/pellimits.php, Ko-fi-Entkopplung). Nur Attrappen: Wegwerf-Ordner, erfundene Konten – kein Panel, kein Ko-fi, keine echten Daten.
 *   php tools/tests/gs_antrag_test.php            (SQLite)
 *   php my.php tools/tests/gs_antrag_test.php     (gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngsa-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.77';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/core/accounts.php';
require_once __DIR__ . '/../../inc/modules/oidc.php';
require_once __DIR__ . '/../../inc/modules/pellimits.php';
require_once __DIR__ . '/../../inc/modules/bans.php';
require_once __DIR__ . '/../../inc/modules/kofirole.php';
require_once __DIR__ . '/../../inc/modules/docs.php';
require_once __DIR__ . '/../../inc/modules/upload.php';
require_once __DIR__ . '/../../inc/admin/gsantrag_tab.php';
require_once __DIR__ . '/../../inc/admin/pellimits_card.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start(); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
acc_schema();
$px = fn() => json_decode(json_encode(plim_export('')), true);   // „users“ ist ein JSON-Objekt
$one = function (string $sql, array $p = []) use ($db) { $s = $db->prepare($sql); $s->execute($p); $v = $s->fetchColumn(); $s->closeCursor(); return $v; };
$sfx = bin2hex(random_bytes(3));
$PW = 'Test-Passwort-123!';
$L = fn(int $id) => user_load($id);
$mkrole = function (string $name, array $perms, int $sys = 0) use ($db) {
    $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, ?)')->execute([$name, $sys]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$addrole = fn(int $uid, int $rid) => $db->prepare('INSERT ' . (db_is_mysql() ? 'IGNORE ' : 'OR IGNORE ') . 'INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, $rid]);
$mem = (int)$one("SELECT id FROM roles WHERE name = 'Mitglied'");

// ---------- Konten + Bestand VOR dem ersten Gebrauch (wie auf dem laufenden Server) ----------
$owner = auth_create('besitzerin' . $sfx, $PW, 1, 'Besitzerin');
$sup = role_by_slug('supporter');
t($sup !== null, 'Rolle „Supporter“ vorhanden (' . $engine . ')');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([(int)$sup['id'], 'panel.access']);   // wie in Produktion: die Rolle trug das Panel-Recht
$S1 = auth_create('sup1' . $sfx, $PW, $mem, 'Sup1'); $S2 = auth_create('sup2' . $sfx, $PW, $mem, 'Sup2'); $N1 = auth_create('norm' . $sfx, $PW, $mem, 'Norm');
foreach ([$S1, $S2] as $x) $addrole($x, (int)$sup['id']);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$S2]);   // auch inaktive Supporter verlieren nichts
t(in_array('panel.access', roles_user_permissions($S1), true) && !in_array('panel.access', roles_user_permissions($N1), true), 'vorher: Supporter hat panel.access über die Rolle, Mitglied nicht');
$planBefore = $px();
t(in_array('supporter', (array)$planBefore['users'][(string)$S1], true) || isset($planBefore['users'][(string)$S1]), 'vorher (Altbestand): Supporter steht mit Panel-Recht im Soll-Stand');

// ---------- Schema + Übernahme des Bestands (H) ----------
gsa_schema();
t(in_array('gsa_requests', db_tables($db), true) && !array_diff(['id', 'user_id', 'kind', 'status', 'slot', 'game', 'reason', 'rules_ok', 'tier', 'origin', 'note', 'decided_by', 'decided_at', 'created', 'updated'], db_columns($db, 'gsa_requests')),
  'Tabelle gsa_requests mit allen Spalten (' . $engine . ')');
$g1 = gsa_grant($S1, 'gameserver'); $s1 = gsa_grant($S1, 'speicher');
t($g1 && $g1['tier'] === 'supporter' && $g1['origin'] === 'bestand' && $s1 && $s1['origin'] === 'bestand', 'Bestand: Supporter bekommt Gameserver (Stufe „supporter“) und Mehr Speicher als genehmigt');
t(gsa_active($S2, 'gameserver') && gsa_active($S2, 'speicher'), 'Bestand: auch ein inaktives Supporter-Konto verliert nichts');
t(!gsa_active($N1, 'gameserver') && !gsa_active($N1, 'speicher'), 'Bestand: Mitglied ohne Supporter-Rolle bekommt nichts');
t(!in_array('panel.access', role_permissions((int)$sup['id']), true), 'Die Rolle „Supporter“ gibt kein Panel-Recht mehr (nur Dank-Abzeichen)');
$gr = gsa_role(false);
t($gr && $gr['kind'] === 'verwaltet' && role_permissions((int)$gr['id']) === ['panel.access'] && (string)$gr['slug'] === GSA_ROLE_SLUG, 'Verwaltete Rolle „Gameserver (genehmigt)“ mit genau dem Recht panel.access');
t(in_array('panel.access', roles_user_permissions($S1), true) && in_array('panel.access', roles_user_permissions($S2), true) && !in_array('panel.access', roles_user_permissions($N1), true), 'Bestand behält die Anmeldung im Panel (jetzt über den genehmigten Antrag)');
$after = $px();
t(($after['users'][(string)$S1] ?? null) === ['supporter', 'mitglied'] && !isset($after['users'][(string)$S2]) && !isset($after['users'][(string)$N1]),
  'Panel-Soll-Stand: Bestand behält die Stufe „supporter“ (keine Herabstufung), inaktives Konto fehlt, Mitglied ohne Panel-Recht fehlt');
$cntAll = (int)$one('SELECT COUNT(*) FROM gsa_requests');
set_setting('gsa_seeded', '0'); gsa_seed();
t((int)$one('SELECT COUNT(*) FROM gsa_requests') === $cntAll && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Anträge: Bestand übernommen'") >= 1, 'Übernahme ist idempotent (zweiter Lauf: keine Doppeleinträge) und im Protokoll');
t(!gsa_insert($S1, 'speicher', 'genehmigt', '', '', 'bestand', time()), 'UNIQUE slot: zweiter genehmigter Eintrag derselben Art/Person unmöglich (' . $engine . ')');

// ---------- Konten für den Rest ----------
$sysRole = $mkrole('Sys' . $sfx, [], 1);
$apprRole = $mkrole('Entscheider' . $sfx, ['gameserver.approve', 'admin.access']);
$plainRole = $mkrole('Ohne' . $sfx, ['links.edit']);
$adm = auth_create('adm' . $sfx, $PW, $sysRole, 'Adm');
$decider = auth_create('dec' . $sfx, $PW, $mem, 'Dec'); $addrole($decider, $apprRole);
$nodec = auth_create('nod' . $sfx, $PW, $plainRole, 'Nod');
$U = []; foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j'] as $k) $U[$k] = auth_create($k . $sfx, $PW, $mem, strtoupper($k));
$actor = fn(int $id) => $L($id);
$o = $actor($owner); $ad = $actor($adm); $de = $actor($decider); $nd = $actor($nodec);
$req = fn(array $u, string $kind, array $in = []) => gsa_request($u, $kind, $in + ['game' => 'Minecraft', 'reason' => 'Ein Server für meine Freunde und mich zum Spielen.', 'rules' => '1']);
$mails = fn(int $uid) => $db->query('SELECT subject, body_text FROM inbox_mail WHERE user_id = ' . $uid . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);

// ---------- Rechte: wer darf entscheiden? ----------
t(PERMISSIONS['gameserver.approve'][1] === 'Verwaltung' && ROLE_PERM_TITLES['gameserver.approve'] === 'Gameserver-Anträge', 'Recht gameserver.approve ist angelegt (Verwaltung) und hat einen Kurztitel');
t(gsa_can_decide($o) && gsa_can_decide($ad) && gsa_can_decide($de) && !gsa_can_decide($nd) && !gsa_can_decide($actor($U['a'])) && !gsa_can_decide(null), 'Entscheiden: Besitzerin, Admin-Systemrolle (alle Rechte), Rolle mit gameserver.approve – sonst niemand');
t(!gsa_can_decide($o + ['preview' => 1]) && !gsa_can_decide($ad + ['preview' => 1]), 'nie in „Ansicht als Rolle“');
t(!in_array('gameserver.approve', roles_user_permissions($U['a']), true) && !in_array('gameserver.approve', role_permissions((int)role_by_slug('moderator')['id']), true), 'Standardrollen (Mitglied, Moderator) haben das Recht nicht');

// ---------- Antrag stellen (B) ----------
$bad = [
    [['game' => ''], '/Spiel/'], [['game' => str_repeat('x', 61)], '/Spiel/'], [['reason' => 'kurz'], '/begründen/'], [['reason' => str_repeat('ä', 501)], '/zu lang/'],
    [['rules' => ''], '/Regeln/'], [['rules' => '0'], '/Regeln/'],
];
$allbad = true; foreach ($bad as [$in, $rx]) if (!throws(fn() => $req($actor($U['a']), 'gameserver', $in), $rx)) { $allbad = false; echo "  angenommen: " . json_encode($in) . "\n"; }
t($allbad && (int)$one("SELECT COUNT(*) FROM gsa_requests WHERE user_id = ?", [$U['a']]) === 0, 'Antrag: ohne Spiel, zu langes Spiel, kurze/zu lange (>500) Begründung, ohne Regel-Bestätigung → abgelehnt, nichts gespeichert');
t(throws(fn() => $req($actor($U['a']), 'quatsch'), '/Unbekannte/') && throws(fn() => $req($actor($U['a']) + ['preview' => 1], 'gameserver'), '/Ansicht als Rolle/') && throws(fn() => $req([], 'gameserver')), 'Antrag: unbekannte Art, „Ansicht als Rolle“, nicht angemeldet → abgelehnt');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['j']]);
t(throws(fn() => $req($actor($U['j']), 'gameserver'), '/nicht aktiv/'), 'Antrag: inaktives Konto abgelehnt');
$db->prepare('UPDATE users SET active = 1, expires_at = ? WHERE id = ?')->execute(['2000-01-01 00:00:00', $U['j']]);
t(throws(fn() => $req($actor($U['j']), 'gameserver'), '/abgelaufen/'), 'Antrag: abgelaufenes Konto abgelehnt');
$db->prepare('UPDATE users SET expires_at = NULL WHERE id = ?')->execute([$U['j']]);
$r = $req($actor($U['a']), 'gameserver', ['reason' => "Zeile eins\nZeile <b>zwei</b> mit Ümläuten"]);
t($r['status'] === 'offen' && $r['slot'] === 'gameserver|' . $U['a'] && $r['game'] === 'Minecraft' && (int)$r['rules_ok'] === GSA_RULES_VERSION && str_contains($r['reason'], "\n") && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Antrag gestellt%' AND detail LIKE ?", ['%#' . $r['id'] . '%']) === 1,
  'Antrag gestellt: offen, Slot, Regel-Version, Zeilenumbruch bleibt, Audit-Eintrag');
t(throws(fn() => $req($actor($U['a']), 'gameserver'), '/schon einen offenen/'), 'ein offener Antrag pro Person und Art');
t($req($actor($U['a']), 'speicher')['status'] === 'offen' && !gsa_insert($U['a'], 'gameserver', 'offen', '', 'x', 'antrag', time(), 'xxxxxxxxxx', 1), 'Mehr Speicher parallel möglich; UNIQUE slot sperrt ein zweites offenes Gameserver-Zeile auch direkt in der Datenbank');
// gebannt: Antrag abgelehnt
$bid = ban_create($o, ['who' => '#' . $U['j'], 'reason' => 'Testbann', 'kind' => 'temp', 'preset' => '1h', 'category' => 'spam']);
t(throws(fn() => $req($actor($U['j']) + ['active' => 1], 'gameserver'), '/gesperrt|nicht aktiv/'), 'Antrag: gebanntes Konto abgelehnt');
ban_lift($o, $bid, 'Test vorbei'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['j']]);

// ---------- Entscheiden + Wirkung (C) ----------
$ida = (int)$r['id'];
t(throws(fn() => gsa_approve($nd, $ida), '/Recht/') && throws(fn() => gsa_approve($actor($U['b']), $ida), '/Recht/') && throws(fn() => gsa_approve($o + ['preview' => 1], $ida), '/Recht/') && gsa_get($ida)['status'] === 'offen'
  && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Antrag: Aktion verweigert' AND level = 'security'") >= 3, 'ohne Recht (auch „Ansicht als Rolle“): Genehmigen verweigert, Antrag bleibt offen, Audit „security“');
t(throws(fn() => gsa_reject($nd, $ida, 'nein')) && throws(fn() => gsa_revoke($nd, $ida, 'nein')) && throws(fn() => gsa_waitlist($nd, $ida)) && throws(fn() => gsa_settings_save($nd, ['max' => '5'])) && throws(fn() => gsa_set_tier($nd, $ida)), 'ohne Recht: Ablehnen, Zurückziehen, Warteliste, Höchstzahl, Stufe – alles verweigert');
t(throws(fn() => admin_gsa_post('gsa_approve', ['id' => $ida], $nd), '/Recht/') && throws(fn() => admin_gsa_post('quatsch', [], $o), '/Unbekannte/') && throws(fn() => admin_gsa_post('gsa_upload', ['upload_mb' => '10'], $de), '/system.manage/'), 'Admin-Aktionen prüfen das Recht noch einmal im Modul');
t(gsa_free() === GSA_DEFAULT_MAX && gsa_max() === 20 && gsa_used() === 0, 'Höchstzahl-Standard 20, nichts belegt (Bestand zählt nicht)');
$msg = gsa_approve($de, $ida, 'Viel Spaß!');
$ga = gsa_grant($U['a'], 'gameserver');
t($ga && $ga['tier'] === 'genehmigt' && (int)$ga['decided_by'] === $decider && str_contains($msg, 'Genehmigt'), 'Genehmigt durch Rolle mit gameserver.approve: Stufe „genehmigt“');
t(in_array('panel.access', roles_user_permissions($U['a']), true) && (int)$one('SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = ?', [$U['a'], GSA_ROLE_SLUG]) === 1, 'Nach Genehmigung: panel.access über die verwaltete Rolle');
$ex = $px();
t(($ex['users'][(string)$U['a']] ?? null) === ['genehmigt', 'mitglied'], 'Panel-Soll-Stand: genehmigter Antrag → Stufe „genehmigt“ (und Mitglied)');
$tiers = array_column($ex['tiers'], null, 'key');
t($tiers['genehmigt']['servers'] === 1 && $tiers['genehmigt']['cpu'] === 200 && $tiers['genehmigt']['memory'] === 4096 && $tiers['genehmigt']['disk'] === 20480 && $tiers['genehmigt']['create'] === true
  && $tiers['mitglied']['create'] === false && $tiers['redakteure']['create'] === true && $tiers['admin']['create'] === true, 'Stufen im Export: „genehmigt“ = 1 Server, 2 Kerne (200 %), 4 GB, 20 GB; Mitglied darf nicht anlegen; Redakteure/Admin unverändert');
$mm = $mails($U['a']);
t(count($mm) === 1 && str_contains($mm[0]['subject'], 'genehmigt') && str_contains($mm[0]['body_text'], 'Viel Spaß!'), 'Benachrichtigung im internen Postfach (inkl. Hinweis)');
t(throws(fn() => gsa_approve($de, $ida), '/nicht \(mehr\)/') && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Antrag genehmigt: Gameserver' AND level = 'security'") === 1, 'derselbe Antrag nicht zweimal; Audit „security“ einmal');
t(throws(fn() => $req($actor($U['a']), 'gameserver'), '/schon genehmigt/'), 'wer schon genehmigt ist, stellt keinen zweiten Antrag');
// Ablehnen
$rb = $req($actor($U['b']), 'gameserver'); $idb = (int)$rb['id'];
t(throws(fn() => gsa_reject($o, $idb, ''), '/Grund/') && throws(fn() => gsa_reject($o, $idb, str_repeat('x', 301)), '/zu lang/'), 'Ablehnen: Grund ist Pflicht (höchstens 300 Zeichen)');
gsa_reject($o, $idb, 'Bitte erst im Panel einladen lassen.');
$gb = gsa_get($idb); $mb = $mails($U['b']);
t($gb['status'] === 'abgelehnt' && $gb['slot'] === null && $gb['note'] === 'Bitte erst im Panel einladen lassen.' && !in_array('panel.access', roles_user_permissions($U['b']), true) && count($mb) === 1 && str_contains($mb[0]['body_text'], 'erst im Panel'), 'Ablehnen: Status, Grund gespeichert, Person benachrichtigt, kein Panel-Recht');
t(throws(fn() => $req($actor($U['b']), 'gameserver'), '/neuen stellen/') && gsa_profile($actor($U['b']))['gameserver']['wait'] !== '', 'nach einer Ablehnung 7 Tage Pause (Hinweis im Profil)');
$rb2 = gsa_request($actor($U['b']), 'gameserver', ['game' => 'Valheim', 'reason' => 'Neuer Versuch nach der Pause, Server für Freunde.', 'rules' => '1'], time() + 8 * 86400);
t($rb2['status'] === 'offen', 'nach 7 Tagen wieder ein Antrag möglich');
gsa_cancel($actor($U['b']), (int)$rb2['id']);
t(gsa_get((int)$rb2['id'])['status'] === 'storniert' && gsa_get((int)$rb2['id'])['slot'] === null && throws(fn() => gsa_cancel($actor($U['c']), (int)$rb2['id']), '/nicht \(mehr\) offen/'), 'Antrag zurückziehen: nur der eigene, offene');
// Selbst-Genehmigung
$rd = $req($de, 'gameserver'); $idd = (int)$rd['id'];
t(throws(fn() => gsa_approve($de, $idd), '/eigenen Antrag/') && gsa_get($idd)['status'] === 'offen', 'den eigenen Antrag entscheidet jemand anderes (Entscheider ohne Besitzerin)');
$ro = $req($o, 'gameserver');
t(str_contains(gsa_approve($o, (int)$ro['id']), 'Genehmigt'), 'Besitzerin darf ihren eigenen Antrag genehmigen');
gsa_revoke($o, (int)$ro['id'], 'Test'); gsa_cancel($de, $idd);

// ---------- Plätze + Warteliste (D) ----------
set_setting(GSA_SETTING_MAX, '2');
t(gsa_used() === 1 && gsa_free() === 1, 'Plätze: 1 von 2 belegt (Bestand „supporter“ zählt nicht)');
$rc = $req($actor($U['c']), 'gameserver'); $rcid = (int)$rc['id'];
gsa_approve($o, $rcid);
t(gsa_used() === 2 && gsa_free() === 0, 'zweiter Platz belegt – voll');
$re = $req($actor($U['e']), 'gameserver');
t($re['status'] === 'warteliste' && gsa_wait_pos($re) === 1 && count($mails($U['e'])) === 1 && str_contains($mails($U['e'])[0]['subject'], 'Warteliste'), 'voll → neuer Antrag direkt auf der Warteliste (Platz 1, Nachricht)');
$rf = $req($actor($U['f']), 'gameserver');
t($rf['status'] === 'warteliste' && gsa_wait_pos($rf) === 2, 'Warteliste: Reihenfolge');
t(throws(fn() => gsa_approve($o, (int)$re['id']), '/Plätze sind vergeben/') && gsa_get((int)$re['id'])['status'] === 'warteliste' && !gsa_active($U['e'], 'gameserver'), 'Warteliste: Genehmigen bei vollen Plätzen blockiert mit Hinweis');
$rs = $req($actor($U['g']), 'speicher');
t(str_contains(gsa_approve($o, (int)$rs['id']), 'Genehmigt') && docs_more_storage($U['g']), '„Mehr Speicher“ braucht keinen Gameserver-Platz');
gsa_revoke($o, $rcid, 'Platz wird gebraucht – bitte melde dich.');
t(gsa_used() === 1 && gsa_free() === 1, 'Zurückziehen gibt den Platz frei');
t(str_contains(gsa_approve($o, (int)$re['id']), 'Genehmigt') && gsa_used() === 2, 'danach: Warteliste-Antrag genehmigt');
set_setting(GSA_SETTING_MAX, '3');
$rg2 = $req($actor($U['h']), 'gameserver');
t($rg2['status'] === 'offen', 'Höchstzahl erhöht → neuer Antrag wieder offen');
set_setting(GSA_SETTING_MAX, '2');
t(throws(fn() => gsa_approve($o, (int)$rg2['id']), '/vergeben/') && str_contains(gsa_waitlist($o, (int)$rg2['id']), 'Warteliste') && gsa_get((int)$rg2['id'])['status'] === 'warteliste', 'offener Antrag bei vollen Plätzen: Hinweis + auf die Warteliste setzen');
t(throws(fn() => gsa_waitlist($o, (int)$rg2['id']), '/nicht \(mehr\)/'), 'Warteliste: nur aus „offen“');
// Einstellungen
t(throws(fn() => gsa_settings_save($o, ['max' => '-1'])) && throws(fn() => gsa_settings_save($o, ['max' => 'x'])) && throws(fn() => gsa_settings_save($o, ['max' => '100001'])) && gsa_max() === 2, 'Höchstzahl: ungültig abgelehnt, nichts geändert');
t(str_contains(gsa_settings_save($de, ['max' => '20']), '20') && gsa_max() === 20 && (int)$one("SELECT COUNT(*) FROM audit_log WHERE action = 'Gameserver: Höchstzahl geändert' AND level = 'security'") >= 1, 'Höchstzahl speichern (Entscheidungsrecht) + Audit');
set_setting(GSA_SETTING_MAX, '2');

// ---------- Entzug (E) ----------
$rrev = gsa_get($rcid);
t($rrev['status'] === 'zurueckgezogen' && $rrev['slot'] === null && $rrev['note'] !== '' && !gsa_active($U['c'], 'gameserver'), 'Zurückziehen: Status, Grund, Slot frei');
t(!in_array('panel.access', roles_user_permissions($U['c']), true) && !isset($px()['users'][(string)$U['c']]), 'Entzug: panel.access weg → Konto fehlt im Soll-Stand → der Abgleich SPERRT die Server (nie löschen)');
t((int)$one('SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.slug = ?', [$U['c'], GSA_ROLE_SLUG]) === 0 && str_contains($mails($U['c'])[count($mails($U['c'])) - 1]['body_text'], 'gesperrt, aber nicht gelöscht'), 'Entzug: Rolle weg, Person erfährt Grund und „gesperrt, nicht gelöscht“');
t(throws(fn() => gsa_revoke($o, $rcid, 'nochmal'), '/nicht \(mehr\)/') && throws(fn() => gsa_revoke($o, (int)$ga['id'], ''), '/Grund/'), 'Zurückziehen: nur genehmigte, Grund Pflicht');
$rn = $req($actor($U['c']), 'gameserver');
t($rn['status'] === 'warteliste' || $rn['status'] === 'offen', 'nach dem Zurückziehen (nicht „abgelehnt“) kann die Person neu beantragen');
gsa_cancel($actor($U['c']), (int)$rn['id']);
// Es gibt keine Löschfunktion: nur Sperren
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/gsantrag.php') . (string)file_get_contents(__DIR__ . '/../../inc/admin/gsantrag_tab.php');
t(!preg_match('/DELETE FROM servers|forceDelete|server.*löschen\(/i', $src) && !preg_match('/\bfunction gsa_(delete|purge|remove)_server/', $src), 'kein Löschen von Panel-Servern im Antrags-Code (nur Sperren über den Abgleich)');

// ---------- Bann (F) ----------
$bid = ban_create($o, ['who' => '#' . $U['a'], 'reason' => 'Testbann zeitlich', 'kind' => 'temp', 'preset' => '1h', 'category' => 'spam']);
$exb = $px();
t(!isset($exb['users'][(string)$U['a']]) && gsa_active($U['a'], 'gameserver'), 'Bann (auch zeitlich): Konto fehlt im Soll-Stand (→ Server gesperrt), die Genehmigung bleibt bestehen');
t(gsa_user_block($L($U['a'])) !== '', 'Bann: Konto ist für Anträge/Genehmigungen gesperrt');
// nur Ban-Eintrag (Konto active = 1 gelassen, wie bei der Prüfung der Dienste) → trotzdem draußen
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['a']]);
t(!isset($px()['users'][(string)$U['a']]), 'Bann zählt auch ohne users.active = 0 (eigene Prüfung im Export)');
ban_lift($o, $bid, 'Bann beendet'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['a']]);
t(($px()['users'][(string)$U['a']] ?? null) === ['genehmigt', 'mitglied'], 'Bann endet: Konto wieder im Soll-Stand mit seiner Stufe (der Agent gibt die Server nach höchstens einer Minute frei)');
// Bann + Antrag eines Dritten
$bid2 = ban_create($o, ['who' => '#' . $U['f'], 'reason' => 'Testbann Zwei', 'kind' => 'perm', 'category' => 'spam']);
t(throws(fn() => gsa_approve($o, (int)$rf['id']), '/Nicht genehmigt/'), 'gebanntes Konto: Genehmigen abgelehnt');
ban_lift($o, $bid2, 'Test'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['f']]);
t(gsa_cancel($actor($U['f']), (int)$rf['id']) !== '', 'Warteliste-Antrag zurückgezogen');
// Wirkung beim Root-Script: Agent prüft jede Minute (kein Stunden-Takt)
$agent = (string)file_get_contents(__DIR__ . '/../../server/libexec/ghostnode-agent.py');
t(str_contains($agent, 'PLIM_EVERY = 55') && str_contains($agent, "'pelican', 'grenzen', 'auto'"), 'Der Agent gleicht die Panel-Grenzen jede Minute ab (Bann/Entzug wirken nach etwa einer Minute, nicht erst stündlich)');

// ---------- Bestand: je Konto auf „genehmigt“ setzen (H) ----------
$g1 = gsa_grant($S1, 'gameserver');
t(throws(fn() => gsa_set_tier($nd, (int)$g1['id'])) && throws(fn() => gsa_set_tier($o, (int)$ga['id'], 'genehmigt'), '/diese Stufe schon/'), 'Stufe setzen: nur mit Recht, nicht dieselbe Stufe');
set_setting(GSA_SETTING_MAX, '20');
$usedBefore = gsa_used();
gsa_set_tier($o, (int)$g1['id']);
t(gsa_grant($S1, 'gameserver')['tier'] === 'genehmigt' && gsa_used() === $usedBefore + 1 && ($px()['users'][(string)$S1] ?? null) === ['genehmigt', 'mitglied'] && gsa_grant($S2, 'gameserver')['tier'] === 'supporter', 'Bestand: Knopf setzt nur dieses Konto auf „genehmigt“ (zählt dann als Platz), das andere bleibt');

// ---------- Leitung 2026-12-12: Antrag = immer „genehmigt“, höher nur ausdrücklich; nie „admin“; nie die eigene ----------
$redRole = $mkrole('Redakteure', ['panel.access']);   // Rollen-Name der alten Stufe „redakteure“
$RD = auth_create('red' . $sfx, $PW, $mem, 'Red'); $addrole($RD, $redRole);
t(($px()['users'][(string)$RD] ?? null) === ['mitglied'], 'Rolle „Redakteure“ mit Panel-Recht, aber ohne Antrag: kein Anlegen (nur „mitglied“)');
gsa_approve($o, (int)$req($actor($RD), 'gameserver')['id']);
$grd = gsa_grant($RD, 'gameserver');
t($grd['tier'] === 'genehmigt' && ($px()['users'][(string)$RD] ?? null) === ['genehmigt', 'mitglied'], 'Redakteur mit genehmigtem Antrag: Stufe „genehmigt“ (1 Server), nicht „redakteure“');
t(throws(fn() => gsa_set_tier($o, (int)$grd['id'], 'admin'), '/gibt es nicht/') && throws(fn() => gsa_set_tier($o, (int)$grd['id'], 'mitglied'), '/gibt es nicht/'), 'Stufe setzen: nie „admin“ (und keine unbekannte Stufe)');
$addrole($decider, $redRole);
gsa_approve($o, (int)$req($de, 'gameserver')['id']);
$gde = gsa_grant($decider, 'gameserver');
t(throws(fn() => gsa_set_tier($de, (int)$gde['id'], 'redakteure'), '/eigene Stufe/') && gsa_grant($decider, 'gameserver')['tier'] === 'genehmigt', 'Stufe setzen: nie die eigene (außer Besitzerin)');
$u0 = gsa_used();
gsa_set_tier($de, (int)$grd['id'], 'redakteure');
t(gsa_grant($RD, 'gameserver')['tier'] === 'redakteure' && ($px()['users'][(string)$RD] ?? null) === ['redakteure', 'mitglied'] && gsa_used() === $u0, 'ausdrücklich „redakteure“ gesetzt → Stufe im Soll-Stand; Antrag belegt weiter seinen Platz');
// Bestand → „genehmigt“ nur mit freiem Platz
$g2 = gsa_grant($S2, 'gameserver');
set_setting(GSA_SETTING_MAX, (string)gsa_used());
t(throws(fn() => gsa_set_tier($o, (int)$g2['id'], 'genehmigt'), '/Plätze sind vergeben/') && gsa_grant($S2, 'gameserver')['tier'] === 'supporter', 'Bestand → „genehmigt“ ohne freien Platz: Hinweis, nichts geändert');
set_setting(GSA_SETTING_MAX, '20');
// Plätze: gebannt behält, inaktiv/abgelaufen/gelöscht nicht
$u1 = gsa_used();
$bidR = ban_create($o, ['who' => '#' . $RD, 'reason' => 'Testbann Platz', 'kind' => 'temp', 'preset' => '1h', 'category' => 'spam']);
$uBan = gsa_used();
ban_lift($o, $bidR, 'Test'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$RD]);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$RD]); $uOff = gsa_used();
$db->prepare('UPDATE users SET active = 1, expires_at = ? WHERE id = ?')->execute(['2000-01-01 00:00:00', $RD]); $uExp = gsa_used();
$db->prepare('UPDATE users SET expires_at = NULL WHERE id = ?')->execute([$RD]);
t($uBan === $u1 && $uOff === $u1 - 1 && $uExp === $u1 - 1 && gsa_used() === $u1, 'Plätze: gebanntes Konto behält seinen Platz, inaktives/abgelaufenes belegt keinen');
// Zurückziehen bei weiterem Panel-Recht (Rolle „Redakteure“): Panel nutzen ja, eigene Server sperren („lock“)
gsa_revoke($o, (int)$grd['id'], 'Test: Server nicht genutzt.');
$ex = $px();
$mr = $mails($RD); $last = end($mr);
t(($ex['users'][(string)$RD] ?? null) === ['mitglied'] && in_array((string)$RD, $ex['lock'], true) && !in_array((string)$U['a'], $ex['lock'], true)
  && str_contains((string)$last['body_text'], 'eigenen Server') && str_contains((string)$last['body_text'], 'nicht gelöscht'), 'Zurückziehen mit weiterem Panel-Recht: Panel nutzen (mitglied), Konto in „lock“ → eigene Server gesperrt; Nachricht stimmt');
gsa_approve($o, (int)$req($actor($RD), 'gameserver')['id']);
t(!in_array((string)$RD, $px()['lock'], true), 'neue Genehmigung → nicht mehr gesperrt');
// fail-closed: Bann-Liste nicht lesbar
$pfx = db_is_mysql() ? (string)($GLOBALS['__db_cfg']['prefix'] ?? '') : '';
$db->exec('ALTER TABLE ban_links RENAME TO ' . $pfx . 'ban_links_x');
$fc = [gsa_banned($U['h']), gsa_user_block($actor($U['h'])), throws(fn() => plim_export(''), '/Bann-Liste/')];
$db->exec('ALTER TABLE ban_links_x RENAME TO ' . $pfx . 'ban_links');
t($fc[0] === true && $fc[1] !== '' && $fc[2] && !gsa_banned($U['h']), 'Bann-Liste nicht lesbar: als gebannt behandeln (kein Antrag/keine Genehmigung), Soll-Stand wird nicht erzeugt (nie „alle sperren“)');

// ---------- Mehr Speicher ----------
$gsp = gsa_grant($U['g'], 'speicher');
t($gsp && docs_storage_for($U['g'])[2] === true && upl_quota($U['g']) === gsa_upload_mb() * 1048576, 'Mehr Speicher genehmigt: CryptPad-Anzeige + Upload-Kontingent');
t(!docs_more_storage($U['h']) && upl_quota($U['h']) < gsa_upload_mb() * 1048576, 'ohne Genehmigung: normaler Speicher');
gsa_revoke($o, (int)$gsp['id'], 'Missbrauch des Speichers.');
t(!docs_more_storage($U['g']) && upl_quota($U['g']) < gsa_upload_mb() * 1048576, 'Mehr Speicher zurückgezogen → wieder normal');

// ---------- Ko-fi entkoppelt (G) ----------
$kr = kr_role();
t(KOFI_ROLE_ALLOWED_PERMS === [] && kr_role_why($kr) === '' && role_permissions((int)$kr['id']) === [], 'Ko-fi-Rolle „Supporter“ trägt keine Rechte (Positivliste leer)');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([(int)$kr['id'], 'panel.access']);
t(kr_role_why(kr_role()) !== '' && !kr_active($U['i']), 'trägt die Rolle doch panel.access, vergibt Ko-fi sie nicht');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([(int)$kr['id']]);
$addrole($U['i'], (int)$kr['id']);
t(!in_array('panel.access', roles_user_permissions($U['i']), true) && !gsa_active($U['i'], 'gameserver') && !isset($px()['users'][(string)$U['i']]) && !docs_more_storage($U['i']), 'Supporter-Rolle (Ko-fi/Nexus): kein Panel-Recht, kein Gameserver, kein Speicher');

// ---------- verwaltete Rolle: Abgleich, Schutz ----------
$gr = gsa_role(false);
t((roles_managed_state($U['a'])['gameserver_nutzer'] ?? null) === true && (roles_managed_state($U['c'])['gameserver_nutzer'] ?? null) === false && isset(ROLE_MANAGED['gameserver_nutzer']), 'roles_managed_state: genehmigt → true, sonst false');
$addrole($U['c'], (int)$gr['id']); roles_sync_managed($U['c']);
t((int)$one('SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ?', [$U['c'], (int)$gr['id']]) === 0, 'Abgleich entzieht die Rolle, wenn kein genehmigter Antrag besteht (nie von Hand dauerhaft)');
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([(int)$gr['id'], 'users.manage']);
t(!gsa_role_ok() && gsa_role_state($U['a']) === null, 'Rolle mit zusätzlichem Recht: Zustand „nicht lesbar“ → keine Änderung durch den Abgleich');
$rz = $req($actor($U['d']), 'gameserver'); gsa_approve($o, (int)$rz['id']);
t(!in_array('users.manage', roles_user_permissions($U['d']), true) && (int)$one('SELECT COUNT(*) FROM user_roles WHERE user_id = ? AND role_id = ?', [$U['d'], (int)$gr['id']]) === 0, 'Genehmigung vergibt eine Rolle mit fremden Rechten nie (kein Rechte-Gewinn)');
$db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([(int)$gr['id'], 'users.manage']);
roles_sync_managed($U['d']);
t(in_array('panel.access', roles_user_permissions($U['d']), true), 'Rolle wieder in Ordnung → Abgleich holt die Vergabe nach');

// ---------- Konto: Profil, Export, Löschen ----------
$pf = gsa_profile($L($U['a']));
t($pf['gameserver']['grant'] !== null && $pf['speicher']['grant'] === null && array_keys($pf) === ['gameserver', 'speicher'], 'Profil liefert Stand je Art');
$exp = gsa_export($U['a']);
t(count($exp) >= 1 && isset($exp[0]['kind']) && !str_contains(json_encode($exp), 'password'), 'Datenexport: eigene Anträge');
gsa_delete_user($U['i']); gsa_delete_user($U['a']);
t((int)$one('SELECT COUNT(*) FROM gsa_requests WHERE user_id IN (?, ?)', [$U['a'], $U['i']]) === 0, 'Kontolöschung entfernt die Anträge');
$me = (string)file_get_contents(__DIR__ . '/../../inc/modules/me.php');
t(str_contains($me, 'gsa_export($uid)') && str_contains($me, 'konto_loeschen($u)') && str_contains((string)file_get_contents(__DIR__ . '/../../inc/modules/konto_loeschen.php'), "'gsa_delete_user'"), 'Datenexport/Kontolöschung rufen die Anträge auf');

// ---------- Zentrale ----------
$rx = $req($actor($U['i']), 'gameserver', ['game' => '<script>alert(1)</script>', 'reason' => '<img src=x onerror=alert(1)> Begründung lang genug']);
set_setting(GSA_SETTING_MAX, '20');
auth_start_session($L($owner)); current_user(true);
ob_start(); admin_gsa_view(); $html = (string)ob_get_clean();
set_setting(GSA_SETTING_MAX, '1');   // voll
ob_start(); admin_gsa_view(); $htmlFull = (string)ob_get_clean();
t(str_contains($html, 'Offene Anträge') && str_contains($html, 'Genehmigt (') && str_contains($html, 'Abgelehnt / zurückgezogen') && str_contains($html, 'name="action" value="gsa_approve"') && str_contains($html, 'name="action" value="gsa_reject"')
  && str_contains($html, 'name="action" value="gsa_revoke"') && str_contains($html, 'name="action" value="gsa_tier"') && str_contains($html, '<option value="redakteure"') && !str_contains($html, '<option value="admin"') && str_contains($html, 'name="action" value="gsa_settings"') && str_contains($html, 'Höchstzahl'), 'Zentrale: offen/genehmigt/abgelehnt, Genehmigen, Ablehnen, Zurückziehen, Stufe setzen, Höchstzahl');
t(!str_contains($html, '<script') && !str_contains($html, '<img src=x') && str_contains($html, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($html, 'onclick') && !str_contains($html, 'example.invalid'), 'Zentrale: Eingaben der Personen maskiert, keine Inline-Skripte');
t(str_contains($htmlFull, 'Alle 1 Plätze belegt') && !str_contains($htmlFull, 'name="action" value="gsa_approve"'), 'Zentrale: bei vollen Plätzen Hinweis statt Genehmigen-Knopf');
$_SESSION = []; current_user(true);
$adminSrc = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($adminSrc, 'GSA_ADMIN_ACTIONS') && str_contains($adminSrc, 'admin_gsa_post($act, $_POST)') && str_contains($adminSrc, 'GSA_ADMIN_TABS[$tab]') && str_contains($adminSrc, 'admin_gsa_view()') && GSA_ADMIN_ACTIONS['gsa_approve'] === 'gameserver.approve'
  && GSA_ADMIN_ACTIONS['gsa_upload'] === 'system.manage' && GSA_ADMIN_TABS['antraege'][2] === ['gameserver.approve'], 'admin.php: Aktionen mit Recht (guard_post), Reiter nur mit gameserver.approve');
$cardNo = sv_plim_card(['installed' => true], null, true);
t(str_contains($cardNo, '[create]') && str_contains($cardNo, 'Anlegen erlaubt') && str_contains($cardNo, 'hängt am genehmigten Antrag') && str_contains($cardNo, 'name="plim[genehmigt][servers]" value="1"'), 'Panel-Grenzen-Karte: „Anlegen erlaubt“, Stufe „genehmigt“ einstellbar, Rollen-Feld nur für Rollen-Stufen');
$vv = plim_validate(plim_form_input(['plim' => ['mitglied' => ['unlimited' => '', 'servers' => '0', 'cpu' => '0', 'ram_gb' => '0', 'disk_gb' => '0', 'create' => '1'], 'genehmigt' => ['servers' => '1', 'cpu' => '300', 'ram_gb' => '6', 'disk_gb' => '30', 'create' => '1']]]));
t($vv['tiers']['mitglied']['create'] === true && $vv['tiers']['genehmigt']['cpu'] === 300 && $vv['tiers']['genehmigt']['create'] === true && plim_validate(plim_form_input(['plim' => []]))['tiers']['genehmigt']['create'] === false, 'Formular → Einstellung: Häkchen „Anlegen“ gilt, Stufe „genehmigt“ einstellbar wie die anderen');

// ---------- Mein Bereich ----------
$mp = (string)file_get_contents(__DIR__ . '/../../me.php');
t(str_contains($mp, "'gameserver' => ['🎮', 'Gameserver']") && str_contains($mp, "'speicher' => ['💾', 'Mehr Speicher']") && str_contains($mp, "case 'gsa_request': case 'gsa_cancel':") && str_contains($mp, 'gsa_request($me, $gk')
  && str_contains($mp, 'Freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung') && !preg_match('/<script(?![^>]*\bsrc=)/i', $mp) && str_contains($mp, 'name="rules"') && str_contains($mp, 'maxlength="<?php echo GSA_REASON_MAX; ?>"'),
  'Mein Bereich: Karten „🎮 Gameserver“ und „💾 Mehr Speicher“, Antrag (Regeln, ≤ 500 Zeichen), Ko-fi-Hinweis, keine Inline-Skripte');
$sp = (string)file_get_contents(__DIR__ . '/../../inc/core/support.php');
t(str_contains($sp, 'SUPPORT_VOLUNTARY_NOTE') && str_contains($sp, 'Freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung.'), 'Tip-Us-Knopf: „Freiwilliger Beitrag zu den Serverkosten, ohne Gegenleistung“');

echo "\n" . ($fails ? "✖ $fails von $n fehlgeschlagen" : "✔ $n Tests bestanden") . " ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
