<?php
require_once __DIR__ . '/lib/rootsrc.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Panel-Grenzen je Rolle (inc/modules/pellimits.php, tools/pel-limits.php, inc/admin/pellimits_card.php):
 * Prüfung der Einstellung, Speichern + Protokoll, Stufen je Rolle/RootAdmin, Soll-Stand fürs Root-Script, Protokoll der Abgleiche,
 * Admin-Karte. Nur Testdaten – keine echten Konten, kein Panel.
 *   php tools/tests/pellimits_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/pellimits_test.php     (dasselbe gegen ein lokales Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnplim-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/admin/pellimits_card.php';
require __DIR__ . '/../pel-limits.php';   // nur die Funktionen (Kommandozeilen-Teil läuft nur bei direktem Aufruf)

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f): bool { try { $f(); return false; } catch (InvalidArgumentException $e) { return true; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) { set_setting(PLIM_SETTING, ''); set_setting('pelican_oidc_client', ''); }

// ---------- Prüfung ----------
$def = plim_config();
t($def['tiers']['redakteure'] === ['roles' => [], 'unlimited' => false, 'create' => true, 'servers' => 5, 'cpu' => 600, 'ram_gb' => 16, 'disk_gb' => 120], 'Vorgabe Redakteure: 5 Server, 600 % CPU, 16 GB, 120 GB');
t($def['tiers']['supporter']['servers'] === 2 && $def['tiers']['supporter']['cpu'] === 300 && $def['tiers']['supporter']['ram_gb'] === 8 && $def['tiers']['supporter']['disk_gb'] === 50, 'Vorgabe Supporter: 2 / 300 / 8 / 50');
t($def['tiers']['genehmigt']['servers'] === 1 && $def['tiers']['genehmigt']['cpu'] === 200 && $def['tiers']['genehmigt']['ram_gb'] === 4 && $def['tiers']['genehmigt']['disk_gb'] === 20 && $def['tiers']['genehmigt']['create'] === true && $def['tiers']['genehmigt']['roles'] === [],
  'Vorgabe „genehmigt“ (Antrag): 1 Server / 200 % (2 Kerne) / 4 GB / 20 GB, Anlegen erlaubt, hängt nicht an Rollen');
t($def['tiers']['mitglied']['create'] === false && $def['tiers']['mitglied']['servers'] === 0 && $def['tiers']['admin']['create'] === true && array_keys(PLIM_TIERS) === ['admin', 'redakteure', 'supporter', 'genehmigt', 'mitglied'],
  'Vorgabe Mitglied: kein Anlegen (Panel nutzen ja), Admin darf immer; Stufen-Reihenfolge');
t($def['tiers']['admin']['unlimited'] === true && $def['tiers']['admin']['roles'] === ['GhostNode Admin', 'Administrator'] && $def['manual'] === [], 'Vorgabe GhostNode Admin: unbegrenzt, keine manuellen Einträge');
$v = plim_validate(['tiers' => ['admin' => ['roles' => ' Supporter ,supporter, Helfer  Team ', 'unlimited' => 1], 'redakteure' => ['roles' => 'Redakteure', 'servers' => '3', 'cpu' => '', 'ram_gb' => 8, 'disk_gb' => '50'], 'genehmigt' => ['roles' => 'Supporter', 'servers' => '1']], 'manual' => '7, 3 ;7']);
t($v['tiers']['admin']['roles'] === ['Supporter', 'Helfer Team'] && $v['tiers']['redakteure']['servers'] === 3 && $v['tiers']['redakteure']['cpu'] === 0 && $v['tiers']['genehmigt']['roles'] === [] && $v['tiers']['redakteure']['roles'] === [], 'Rollen: getrimmt, ohne Doppelte (Groß/Klein egal), leere Zahl = 0 (unbegrenzt); „redakteure“/„genehmigt“ ignorieren Rollen-Namen (nur Genehmigung)');
$old = plim_validate(['tiers' => ['mitglied' => ['roles' => 'Mitglied', 'unlimited' => 0, 'servers' => 1, 'cpu' => 200, 'ram_gb' => 4, 'disk_gb' => 20]]]);
t($old['tiers']['mitglied']['create'] === false && plim_validate(['tiers' => ['mitglied' => ['create' => '1']]])['tiers']['mitglied']['create'] === true && plim_validate(['tiers' => ['admin' => ['create' => '0', 'unlimited' => 1]]])['tiers']['admin']['create'] === true, 'ältere Einstellung ohne „create“ → Standard der Stufe (Mitglied: kein Anlegen); Häkchen gilt; Admin immer');
t($v['manual'] === [3, 7] && $v['tiers']['mitglied'] === $def['tiers']['mitglied'], 'manuelle Nummern sortiert ohne Doppelte; fehlende Stufen = Vorgabe');
$bad = [
    ['tiers' => ['mitglied' => ['servers' => '-1']]], ['tiers' => ['mitglied' => ['cpu' => '2.5']]], ['tiers' => ['mitglied' => ['ram_gb' => '1e3']]],
    ['tiers' => ['mitglied' => ['disk_gb' => '100001']]], ['tiers' => ['mitglied' => ['servers' => '1001']]], ['tiers' => ['mitglied' => ['cpu' => [1]]]],
    ['tiers' => ['redakteure' => ['roles' => '<script>alert(1)</script>']]], ['tiers' => ['redakteure' => ['roles' => "x'; DROP TABLE users;--"]]],
    ['tiers' => ['redakteure' => ['roles' => implode(',', array_map(fn($i) => 'R' . $i, range(1, 11)))]]], ['tiers' => ['redakteure' => ['roles' => [['x']]]]],
    ['manual' => '1; DROP'], ['manual' => '0'], ['manual' => '-3'], ['manual' => '99999999999'], ['manual' => [1.5]], ['manual' => range(1, 501)],
];
$all = true; foreach ($bad as $i => $b) if (!throws(fn() => plim_validate($b))) { $all = false; echo "  angenommen: #$i\n"; }
t($all, 'ungültige Werte (negativ, Komma, zu groß, HTML/SQL in Rollen, zu viele Rollen, falsche Nummern) → abgelehnt');

// ---------- Speichern + Protokoll ----------
$admin = ['id' => null, 'username' => 'test-admin'];
$cnt = fn(string $a) => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $db->quote($a))->fetchColumn();
$a0 = $cnt('Panel-Grenzen geändert');
$msg = plim_save(['tiers' => ['supporter' => ['roles' => 'Supporter', 'servers' => 3, 'cpu' => 300, 'ram_gb' => 8, 'disk_gb' => 50]], 'manual' => '12'], $admin);
$cfg = plim_config();
t(strpos($msg, 'gespeichert') !== false && $cfg['tiers']['supporter']['servers'] === 3 && $cfg['tiers']['supporter']['roles'] === [] && $cfg['manual'] === [12], 'speichern: Wert und manuelle Liste übernommen');
t($cnt('Panel-Grenzen geändert') === $a0 + 1, 'speichern: Protokoll-Eintrag');
$st = $db->prepare('SELECT detail, level FROM audit_log WHERE action = ? ORDER BY id DESC'); $st->execute(['Panel-Grenzen geändert']); $row = $st->fetch();
t(strpos($row['detail'], PLIM_TIERS['supporter'] . ': 3 Server') !== false && strpos($row['detail'], 'manuell neu: #12') !== false && $row['level'] === 'security', 'Protokoll nennt die Änderung (Stufe + manuell), Stufe „security“');
t(strpos(plim_save(['tiers' => $cfg['tiers'], 'manual' => [12]], $admin), 'unverändert') !== false && $cnt('Panel-Grenzen geändert') === $a0 + 1, 'unverändert: kein neuer Protokoll-Eintrag');
t(throws(fn() => plim_save(['tiers' => ['mitglied' => ['servers' => 'viele']]], $admin)) && plim_config()['tiers']['supporter']['servers'] === 3, 'ungültig: nichts gespeichert');
set_setting(PLIM_SETTING, '{kaputt'); t(plim_config()['tiers']['supporter']['servers'] === 2, 'kaputte Einstellung → Vorgabe der Besitzerin');
set_setting(PLIM_SETTING, json_encode(['tiers' => ['mitglied' => ['servers' => -5]]])); t(plim_config()['tiers']['mitglied']['servers'] === 0 && plim_config()['tiers']['mitglied']['create'] === false, 'ungültig gespeicherte Werte → Vorgabe');
plim_save(['tiers' => PLIM_DEFAULT, 'manual' => [12]], $admin);

// ---------- Stufen ----------
$cfg = plim_config();
t(plim_effective($cfg, ['Redakteure'], false) === 'mitglied' && plim_effective($cfg, ['redakteur'], false) === 'mitglied', 'Rolle „Redakteure“ allein gibt keine Stufe (Besitzerin 2026-12-12: nur die Genehmigung)');
t(plim_effective($cfg, ['Supporter'], false) === 'mitglied' && plim_effective($cfg, ['Mitglied'], false) === 'mitglied' && plim_effective($cfg, ['Irgendwas'], false) === 'mitglied', 'Rolle „Supporter“ (Dank-Abzeichen) gibt keine Stufe – sonst Mitglied (kein Anlegen)');
t(plim_effective($cfg, [], false, 'genehmigt') === 'genehmigt' && plim_effective($cfg, [], false, 'supporter') === 'supporter' && plim_effective($cfg, ['Redakteure'], false, 'genehmigt') === 'genehmigt' && plim_effective($cfg, [], false, 'redakteure') === 'redakteure' && plim_effective($cfg, [], true, 'genehmigt') === 'admin', 'Stufe nur aus der Genehmigung (auch Redakteure: „genehmigt“, außer ausdrücklich gesetzt); RootAdmin bleibt „admin“');
t(plim_effective($cfg, ['Supporter'], true) === 'admin' && plim_effective($cfg, ['GhostNode Admin'], false) === 'admin', 'RootAdmin oder Rolle „GhostNode Admin“ → unbegrenzt');
t(plim_candidates($cfg, ['Supporter', 'Redakteure', 'Administrator'], false) === ['admin', 'mitglied'] && plim_candidates($cfg, ['Redakteure'], false, 'genehmigt') === ['genehmigt', 'mitglied'], 'mehrere Rollen: alle passenden Stufen, höchste zuerst (Rollen-Namen nur noch für „admin“ bei Systemrollen)');
t(plim_tier_text($cfg['tiers']['redakteure']) === '5 Server · 600 % CPU · 16 GB RAM · 120 GB Platte' && plim_tier_text($cfg['tiers']['admin']) === 'unbegrenzt' && str_contains(plim_tier_text($cfg['tiers']['mitglied']), 'kein eigenes Anlegen'), 'Kurztext einer Stufe');

// ---------- Soll-Stand fürs Root-Script ----------
$sfx = bin2hex(random_bytes(3));
$mkrole = function (string $name, array $perms, int $sys = 0) use ($db) {
    $db->prepare('INSERT INTO roles (name, is_system) VALUES (?, ?)')->execute([$name, $sys]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
// Übernahme des Bestands (gsantrag) vorher auslösen – sonst würden die folgenden Test-Konten als Bestand übernommen
require_once __DIR__ . '/../../inc/modules/gsantrag.php'; gsa_schema();
// eigene Rollen-Namen je Lauf (MySQL-Testdatenbank wird geteilt) – Zuordnung über die Einstellung
plim_save(['tiers' => ['admin' => ['roles' => 'GhostNode Admin ' . $sfx, 'unlimited' => 1], 'redakteure' => ['roles' => 'Redakteure ' . $sfx, 'servers' => 5, 'cpu' => 600, 'ram_gb' => 16, 'disk_gb' => 120],
    'supporter' => ['roles' => 'Supporter ' . $sfx, 'servers' => 2, 'cpu' => 300, 'ram_gb' => 8, 'disk_gb' => 50], 'mitglied' => PLIM_DEFAULT['mitglied']], 'manual' => [12, 40]], $admin);
$rA = $mkrole('GhostNode Admin ' . $sfx, ['panel.access']); $rR = $mkrole('Redakteure ' . $sfx, ['panel.access']); $rS = $mkrole('Supporter ' . $sfx, ['panel.access']);
$rM = $mkrole('Mitglied ' . $sfx, ['panel.access']); $rN = $mkrole('Ohne ' . $sfx, ['links.edit']); $rSys = $mkrole('System ' . $sfx, [], 1);
$mk = fn(string $n, int $r) => auth_create($n . $sfx, 'Test-Passwort-123!', $r);
$uA = $mk('pa', $rA); $uR = $mk('pr', $rR); $uS = $mk('ps', $rS); $uM = $mk('pm', $rM); $uN = $mk('pn', $rN); $uSys = $mk('py', $rSys);
$uSup = $mk('pz', $rS); $uOff = $mk('po', $rR); $uExp = $mk('pe', $rR); $uSuNo = $mk('pq', $rN);
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$uOff]);
$db->prepare('UPDATE users SET expires_at = ? WHERE id = ?')->execute(['2000-01-01 00:00:00', $uExp]);
// Anträge: Stufe „genehmigt“ für $uM, Bestand „supporter“ für $uS – nur der genehmigte Antrag zählt, nie die Rolle „Supporter“
require_once __DIR__ . '/../../inc/modules/gsantrag.php';
$uPlain = $mk('pp', $rM);   // Panel-Recht, aber kein genehmigter Antrag
// Sicherheitsprüfung 2026-12-12: Rollen-Namen ohne Antrag geben kein Anlegen; mit Antrag nie „admin“ über einen Namen (nur RootAdmins/Systemrolle)
$uRG = $mk('prg', $rR); $uAG = $mk('pag', $rA);
gsa_insert($uRG, 'gameserver', 'genehmigt', 'genehmigt', '', 'antrag', time());
$uRX = $mk('prx', $rM); gsa_insert($uRX, 'gameserver', 'genehmigt', 'redakteure', '', 'antrag', time());   // ausdrücklich gesetzte Stufe
gsa_insert($uAG, 'gameserver', 'genehmigt', 'genehmigt', '', 'antrag', time());
gsa_insert($uM, 'gameserver', 'genehmigt', 'genehmigt', '', 'antrag', time());
gsa_insert($uS, 'gameserver', 'genehmigt', 'supporter', '', 'bestand', time());
$ex = json_decode(json_encode(plim_export("# Kommentar\n@pz" . $sfx . "\nPQ" . $sfx . "\n")), true);
$u = $ex['users'];
t($ex['v'] === 2 && $ex['ok'] === true && $ex['perm'] === 'panel.access' && $ex['manual'] === [12, 40], 'Soll-Stand: Version, Recht, manuelle Liste');
t(($u[(string)$uS] ?? null) === ['supporter', 'mitglied'] && ($u[(string)$uM] ?? null) === ['genehmigt', 'mitglied'], 'Stufen: Antrag (genehmigt/Bestand supporter), sonst Mitglied – die Rolle „Supporter“ gibt nichts');
t(($u[(string)$uA] ?? null) === ['mitglied'] && ($u[(string)$uR] ?? null) === ['mitglied'], 'ohne Antrag: Rollen-Name „GhostNode Admin“/„Redakteure“ (keine Systemrolle) gibt kein Anlegen – nur „mitglied“');
t(($u[(string)$uRG] ?? null) === ['genehmigt', 'mitglied'] && ($u[(string)$uAG] ?? null) === ['genehmigt', 'mitglied'], 'mit Antrag: immer „genehmigt“ – Rollen-Name „Redakteure“/„GhostNode Admin“ hebt die Stufe nicht');
t(($u[(string)$uSup] ?? null) === ['admin', 'mitglied'], 'RootAdmin (Liste von root über stdin, „@“ und Groß/Klein egal) → admin');
t(($u[(string)$uPlain] ?? null) === ['mitglied'] && isset($u[(string)$uSys]) && !isset($u[(string)$uN]) && !isset($u[(string)$uSuNo]), 'System-Rolle hat alle Rechte; ohne Panel-Recht fehlt man (auch als RootAdmin)');
t(!isset($u[(string)$uOff]) && !isset($u[(string)$uExp]), 'deaktivierte und abgelaufene Konten fehlen (→ Server werden gesperrt)');
$tiers = array_column($ex['tiers'], null, 'key');
t(array_keys($tiers) === ['admin', 'redakteure', 'supporter', 'genehmigt', 'mitglied'] && $tiers['mitglied']['create'] === false && $tiers['genehmigt'] === ['key' => 'genehmigt', 'create' => true, 'servers' => 1, 'cpu' => 200, 'memory' => 4096, 'disk' => 20480] && $tiers['redakteure']['memory'] === 16384 && $tiers['redakteure']['disk'] === 122880 && $tiers['admin'] === ['key' => 'admin', 'create' => true, 'servers' => 0, 'cpu' => 0, 'memory' => 0, 'disk' => 0], 'Stufen in Rangfolge, RAM/Platte in MiB, unbegrenzt = 0');
t(strpos((string)json_encode(plim_export('')), '"users":{') !== false, 'Soll-Stand: „users“ ist ein JSON-Objekt');
// Zusammenspiel: der Soll-Stand besteht die strenge Prüfung des Root-Scripts (plim_py plan aus server/ghostnode-root.sh)
$sh = (string)root_src(dirname(__DIR__, 2));
if (preg_match("/^PLIM_PY='(.*?)\n'\n/ms", $sh, $m) && is_executable('/usr/bin/python3')) {
    file_put_contents($tmp . '/plim.py', $m[1]);
    $p = proc_open(['/usr/bin/python3', '-I', $tmp . '/plim.py', 'plan'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], json_encode(plim_export("pz" . $sfx . "\n"), JSON_UNESCAPED_SLASHES)); fclose($pipes[0]);
    $plan = json_decode((string)stream_get_contents($pipes[1]), true); proc_close($p);
    t(($plan['users'][(string)$uSup]['t'] ?? '') === 'admin' && ($plan['users'][(string)$uRX]['t'] ?? '') === 'redakteure' && ($plan['users'][(string)$uRX]['memory'] ?? 0) === 16384 && ($plan['users'][(string)$uRG]['t'] ?? '') === 'genehmigt' && ($plan['users'][(string)$uR]['create'] ?? true) === false
        && ($plan['users'][(string)$uM]['t'] ?? '') === 'genehmigt' && ($plan['users'][(string)$uM]['create'] ?? null) === true && ($plan['users'][(string)$uPlain]['create'] ?? false) === false && ($plan['manual'] ?? null) === [12, 40], 'Root-Script nimmt den Soll-Stand an: höchste Stufe, MiB, manuelle Liste, „create“');
} else t(false, 'PLIM_PY im Root-Script gefunden');
// Recht der Panel-App aus der OIDC-App (vom Root-Script eingestellt)
oidc_schema(); oidc_pelican_client('https://panel.site.test/auth/oauth/callback/ghostnode', false, 'links.edit');
$ex2 = json_decode(json_encode(plim_export('')), true);
t($ex2['perm'] === 'links.edit' && isset($ex2['users'][(string)$uN]) && !isset($ex2['users'][(string)$uR]), 'Recht der Panel-App (OIDC) gilt für die Auswahl');
oidc_pelican_client('https://panel.site.test/auth/oauth/callback/ghostnode', false, 'panel.access');

// ---------- Protokoll der Abgleiche (vom Root-Script) ----------
$s0 = $cnt('Panel-Server gesperrt'); $f0 = $cnt('Panel-Server freigegeben'); $o0 = $cnt('Panel: mehr Server als erlaubt'); $g0 = $cnt('Panel-Grenzen übernommen');
$nlog = plim_log(['suspended' => [['server' => 12, 'user' => 2, 'sub' => (string)$uR]], 'unsuspended' => [['server' => 13, 'user' => 3, 'sub' => '99999999']],
    'over' => [['user' => 1, 'sub' => (string)$uS, 'servers' => 3, 'allowed' => 2]], 'limits' => [['user' => 1, 'sub' => (string)$uS, 'tier' => 'supporter<x>']], 'quatsch' => [1]]);
t($nlog === 4 && $cnt('Panel-Server gesperrt') === $s0 + 1 && $cnt('Panel-Server freigegeben') === $f0 + 1 && $cnt('Panel: mehr Server als erlaubt') === $o0 + 1 && $cnt('Panel-Grenzen übernommen') === $g0 + 1, 'Abgleich-Ergebnis → Protokoll (gesperrt, freigegeben, zu viele, Grenzen)');
$st = $db->prepare('SELECT detail, username FROM audit_log WHERE action = ? ORDER BY id DESC'); $st->execute(['Panel-Server gesperrt']); $row = $st->fetch();
t(strpos($row['detail'], '@pr' . $sfx) !== false && strpos($row['detail'], 'Server #12') !== false && $row['username'] === 'ghostnode-root', 'Protokoll: Webseiten-Name, Server, von ghostnode-root');
$st->execute(['Panel-Grenzen übernommen']); t(strpos($st->fetch()['detail'], '<x>') === false, 'Protokoll: Stufen-Name bereinigt');
t(plim_log([]) === 0 && plim_log(['suspended' => ['kaputt']]) === 0, 'leeres/kaputtes Ergebnis: kein Eintrag');

// ---------- Admin-Karte ----------
t(sv_plim_card(null) === '' && sv_plim_card(['installed' => false]) === '', 'Karte nur mit eingerichtetem Panel');
$stat = ['updated' => time() - 60, 'plugin' => true, 'suspended_total' => 1, 'errors' => [],
    'users' => [['id' => 12, 'username' => '<b>evil</b>', 'sub' => (string)$uR, 'tier' => 'redakteure', 'servers' => 6, 'over' => true, 'suspended' => 0, 'manual' => true],
                ['id' => 13, 'username' => 'bert', 'sub' => '999999', 'tier' => '', 'servers' => 2, 'over' => false, 'suspended' => 2, 'manual' => false]]];
$h = sv_plim_card(['installed' => true], $stat, true);
t(strpos($h, '🎮 Panel-Grenzen je Rolle') !== false && strpos($h, 'name="action" value="plim_save"') !== false && strpos($h, ' disabled') === false, 'Karte: Formular für RootAdmin');
t(strpos($h, '<b>evil</b>') === false && strpos($h, '&lt;b&gt;evil&lt;/b&gt;') !== false, 'Karte: Namen aus dem Panel werden maskiert');
t(strpos($h, 'value="12" checked') !== false && strpos($h, 'value="13">') !== false && strpos($h, 'name="plim_manual_extra"') !== false && strpos($h, 'value="40"') !== false, 'Karte: manuelle Häkchen + weitere Nummern (40 nicht in der Liste)');
t(strpos($h, '⚠ mehr als erlaubt') !== false && strpos($h, 'kein Panel-Recht · Server gesperrt') !== false && strpos($h, '@pr' . $sfx) !== false, 'Karte: zu viele Server, gesperrte Person, Webseiten-Name');
t(strpos($h, 'name="plim[redakteure][servers]" value="5"') !== false && strpos($h, 'name="plim[redakteure][ram_gb]" value="16"') !== false, 'Karte: Werte der Stufen');
$h2 = sv_plim_card(['installed' => true], null, false);
t(substr_count($h2, ' disabled') >= 10 && strpos($h2, 'noch kein Abgleich') !== false && strpos($h2, 'Noch keine Liste vom Server') !== false, 'Karte: ohne RootAdmin nur Ansicht, ohne Abgleich Hinweis');
t(strpos(sv_plim_card(['installed' => true], ['updated' => time() - 9000, 'plugin' => false, 'users' => [], 'errors' => ['x<y']], true), 'über 2 Stunden alt') !== false, 'Karte: alter Abgleich wird angezeigt');
$fi = plim_form_input(['plim' => ['mitglied' => ['roles' => 'Mitglied', 'servers' => '1', 'cpu' => '200', 'ram_gb' => '4', 'disk_gb' => '20', 'unlimited' => '1']], 'plim_manual' => ['12'], 'plim_manual_extra' => '40, 41']);
$vv = plim_validate($fi);
t($vv['manual'] === [12, 40, 41] && $vv['tiers']['mitglied']['unlimited'] === true && $vv['tiers']['supporter']['servers'] === 0, 'Formular → Einstellung (Häkchen + weitere Nummern; leere Stufe = 0)');
t(isset(PLIM_ADMIN_ACTIONS['plim_save']) && PLIM_ADMIN_ACTIONS['plim_save'] === 'system.manage', 'Aktion braucht system.manage (RootAdmin prüft admin_plim_post)');
t(throws(fn() => admin_plim_post('plim_save', [])), 'ohne Anmeldung / ohne RootAdmin: abgelehnt');

echo "\npellimits_test ($engine): " . ($n - $fails) . " ok, $fails Fehler\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
