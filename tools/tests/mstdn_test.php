<?php
/**
 * Tests für Mastodon: Rollen-Abgleich (Export), Altersfrage mit IP-Sperre (nur Hash), Sperrliste-Einstellungen, Protokoll, Verwaltung.
 * Nur Testdaten – kein echtes Mastodon, keine echten Konten.
 *   php tools/tests/mstdn_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/mstdn_test.php     (gegen ein lokales Test-MySQL)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnmsd-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');   // RootAdmin-Liste im Wegwerf-Ordner (R8: Schalter der automatischen Updates)
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/oauth.php';
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/oidc.php';
require __DIR__ . '/../../inc/modules/mstdn.php';
require __DIR__ . '/../../inc/admin/mastodon_card.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MsdT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$nm = fn(string $p) => $p . bin2hex(random_bytes(3));
$OWN = auth_create($nm('own'), 'Test-Passwort-123!', 1, 'Besitzerin');          // erstes Administrator-Konto = Besitzerin
$ADM = auth_create($nm('adm'), 'Test-Passwort-123!', 1, 'Zweiter Admin');
$MOD = auth_create($nm('mod'), 'Test-Passwort-123!', $mkrole(['social.access', 'social.moderate']), 'Moderator');
$USR = auth_create($nm('usr'), 'Test-Passwort-123!', $mkrole(['social.access']), 'Mitglied');
$NOP = auth_create($nm('nop'), 'Test-Passwort-123!', $mkrole(['social.moderate']), 'Moderator ohne social.access');
$MIN = auth_create($nm('min'), 'Test-Passwort-123!', $mkrole(['social.access', 'social.moderate']), 'Moderator unter 18');

// ---------- Recht ----------
t(isset(PERMISSIONS['social.moderate']) && in_array('social.moderate', role_permissions(1, true), true), 'Recht social.moderate existiert (' . $engine . ')');

// ---------- Rollen ----------
$map = mstdn_role_map();
t($map === ['moderator' => 'Moderator', 'admin' => 'Admin', 'owner' => 'Owner'], 'Vorgabe der Rollen-Namen');
$ex = mstdn_roles_export();
t(($ex['roles'][(string)$OWN] ?? '') === 'Owner' && ($ex['roles'][(string)$ADM] ?? '') === 'Admin' && ($ex['roles'][(string)$MOD] ?? '') === 'Moderator', 'Export: Besitzerin = Owner, Administrator = Admin, social.moderate = Moderator');
t(!isset($ex['roles'][(string)$USR]) && !isset($ex['roles'][(string)$NOP]), 'Export: einfache Mitglieder und Konten ohne social.access ohne Rolle');
$db->prepare('INSERT INTO mstdn_age (user_id, status, ts) VALUES (?, ?, ?)')->execute([$MIN, 'minor', time()]);
t(!isset(mstdn_roles_export()['roles'][(string)$MIN]), 'Export: „unter 18“ bekommt nie eine Rolle');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$MOD]);
t(!isset(mstdn_roles_export()['roles'][(string)$MOD]), 'Export: gesperrtes Konto ohne Rolle (Rolle wird entzogen)');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$MOD]);
$su = user_load($OWN);
mstdn_role_map_save(['moderator' => 'Mod Team', 'admin' => 'Admin', 'owner' => 'Owner'], $su);
t(mstdn_roles_export()['roles'][(string)$MOD] === 'Mod Team', 'Rollen-Namen einstellbar');
t(throws(fn() => mstdn_role_map_save(['moderator' => 'A', 'admin' => 'A', 'owner' => 'B'], $su), '/verschieden/') && throws(fn() => mstdn_role_map_save(['moderator' => 'x;rm', 'admin' => 'Admin', 'owner' => 'Owner'], $su)), 'Rollen-Namen: doppelt/ungültig abgelehnt');
mstdn_role_map_save(['moderator' => 'Moderator', 'admin' => 'Admin', 'owner' => 'Owner'], $su);

// ---------- Altersfrage + IP-Sperre ----------
$A = user_load($USR);
t(mstdn_gate($A) === 'ask', 'Erste Anmeldung: Altersfrage');
t(mstdn_age_answer($A, true) === 'ok' && mstdn_gate($A) === 'ok' && mstdn_age_status($USR) === 'ok', 'Ja → gemerkt, danach keine Frage mehr');
$B = user_load($NOP);
t(mstdn_age_answer($B, false) === 'deny' && mstdn_age_status($NOP) === 'minor' && mstdn_gate($B) === 'deny', 'Nein → Konto dauerhaft „unter 18 – kein Mastodon“');
t(mstdn_age_answer($B, true) === 'deny' && mstdn_age_status($NOP) === 'minor', 'Danach „Ja“ ändert nichts');
$h = mstdn_ip_hash();
t(preg_match('/^[0-9a-f]{64}$/', $h) === 1 && $h !== hash('sha256', '203.0.113.7') && mstdn_ip_blocked(), 'IP-Sperre gesetzt, nur als HMAC (64 Hex)');
$all = ''; foreach (['mstdn_ipblock', 'mstdn_age', 'audit_log'] as $tb) foreach ($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC) as $r) $all .= json_encode($r);
t(!str_contains($all, '203.0.113.7') || (function () use ($db) { /* audit_log führt die Anfrage-IP des Systems selbst; Mastodon-Tabellen und Texte dürfen sie nie enthalten */ $x = ''; foreach (['mstdn_ipblock', 'mstdn_age'] as $tb) foreach ($db->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC) as $r) $x .= json_encode($r); $a = $db->query("SELECT detail FROM audit_log WHERE action LIKE 'Mastodon%'")->fetchAll(PDO::FETCH_COLUMN); return !str_contains($x . implode('', $a), '203.0.113.7'); })(), 'Klartext-IP nie in Mastodon-Tabellen oder -Protokolltexten');
$C = user_load($MOD);
t(mstdn_gate($C) === 'deny' && mstdn_age_answer($C, true) === 'deny' && mstdn_age_status($MOD) === '', 'Neues, noch unbestätigtes Konto vom gesperrten Anschluss: gesperrt, „Ja“ umgeht es nicht');
t(mstdn_gate($A) === 'ok', 'Bereits bestätigte Erwachsene vom gleichen Anschluss bleiben zugelassen');
$_SERVER['REMOTE_ADDR'] = '198.51.100.9';
t(mstdn_gate($C) === 'ask', 'Anderer Anschluss: Frage möglich');
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa:bbbb:cccc:dddd'; $h6 = mstdn_ip_hash(); $_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:1:2:3:4';
t($h6 === mstdn_ip_hash() && $h6 !== '', 'IPv6: nur die ersten 64 Bit zählen');
$v4 = mstdn_ip_hash('192.0.2.10');
t(mstdn_ip_hash('::ffff:192.0.2.10') === $v4 && mstdn_ip_hash('::ffff:192.0.2.11') !== $v4 && mstdn_ip_hash('::ffff:192.0.2.11') === mstdn_ip_hash('192.0.2.11'), 'IPv4 in IPv6-Schreibweise (::ffff:…) zählt wie IPv4 – nicht alle IPv4-Anschlüsse in einem /64');
t(mstdn_ip_hash('nicht-ip') === '' && mstdn_ip_hash('') === '', 'ungültige Adresse → kein Hash, keine Sperre');
$src = (string)file_get_contents(__DIR__ . '/../../inc/modules/mstdn.php');
t((bool)preg_match('/if \(\$adult\) \{(?:(?!\n    \}).)*\n    \}/s', $src, $mm) && !str_contains($mm[0], 'DELETE'), '„Ja“ überschreibt nie ein gleichzeitiges „Nein“ (nur INSERT, kein DELETE)');
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
// Ablauf
$db->prepare('UPDATE mstdn_ipblock SET until_ts = ?')->execute([time() - 5]);
t(!mstdn_ip_blocked() && mstdn_ip_purge() === 1, 'IP-Sperre läuft ab und wird aufgeräumt');
set_setting('mstdn_ip_days', '5'); t(mstdn_ip_days() === 5, 'Dauer einstellbar');
$D = user_load($MIN); mstdn_age_answer($D, false);   // MIN ist schon „minor“ (Test oben): bleibt minor, setzt aber keine neue Sperre
t(!mstdn_ip_blocked(), 'bereits markiertes Konto setzt keine neue IP-Sperre');
$E = user_load($ADM); mstdn_age_answer($E, false);
$until = (int)$db->query('SELECT until_ts FROM mstdn_ipblock')->fetchColumn();
t($until > time() + 4 * 86400 && $until <= time() + 5 * 86400, 'neue Sperre mit eingestellter Dauer (5 Tage)');
set_setting('mstdn_ip_days', 'abc'); t(mstdn_ip_days() === 90, 'ungültige Dauer → 90 Tage');
// Verwaltung
$ov = mstdn_gate_overview();
t(count($ov['ips']) === 1 && strlen($ov['ips'][0]['id']) === 12 && $ov['adults'] === 1 && count($ov['minors']) >= 3, 'Übersicht: Zähler und Liste (nur Hash-Anfang)');
t(throws(fn() => mstdn_ip_remove('zz', $su)) && throws(fn() => mstdn_ip_remove('00000000', $su)), 'IP-Sperre entfernen: ungültige/unbekannte Kennung abgelehnt');
t(mstdn_ip_remove($ov['ips'][0]['id'], $su) === 1 && !mstdn_ip_blocked(), 'einzelne IP-Sperre entfernt');
mstdn_age_answer(user_load($USR) + [], true); $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$F = user_load($MOD); $db->prepare('DELETE FROM mstdn_age WHERE user_id = ?')->execute([$MOD]); mstdn_age_answer($F, false);
t(mstdn_ip_remove('', $su) === 1 && !mstdn_ip_blocked(), 'alle IP-Sperren entfernt');
t(str_contains(mstdn_age_reset($MOD, $su), 'wieder nach dem Alter') && mstdn_age_status($MOD) === '' && throws(fn() => mstdn_age_reset(999999, $su)), 'Altersmarkierung zurücksetzen (Konto wird wieder gefragt)');
$aud = $db->query("SELECT action FROM audit_log WHERE action LIKE 'Mastodon%'")->fetchAll(PDO::FETCH_COLUMN);
t(in_array('Mastodon: Altersfrage – unter 18', $aud, true) && in_array('Mastodon: IP-Sperre entfernt', $aud, true) && in_array('Mastodon: Altersmarkierung zurückgesetzt', $aud, true) && in_array('Mastodon: Altersfrage bestätigt', $aud, true), 'Protokoll: Altersfrage, IP-Sperre, Zurücksetzen');
t(!in_array('Verified 18+', array_map(fn($p) => $p, role_permissions((int)user_load($USR)['role_id'], false)), true), 'Antwort „Ja“ schaltet kein Verified 18+ frei (keine 18+-Daten geschrieben)');

// ---------- Anmelde-Hook ----------
$oa = (string)file_get_contents(__DIR__ . '/../../oauth.php');
t(str_contains($oa, 'mstdn_is_app($req[0])') && str_contains($oa, "mstdn_age_answer(") && str_contains($oa, '!$askAge && oidc_first_party') && str_contains($oa, "'interaction_required'"), 'oauth.php: Altersfrage vor der Zustimmung, bei prompt=none interaction_required, kein Auto-Login ohne Antwort');
t(str_contains($oa, "if (\$req) {\n    require_once __DIR__ . '/inc/modules/mstdn.php';") && str_contains($oa, '!$askAge && !$ageAnswered &&'), 'oauth.php: Altersfrage für die Mastodon-Kennung unabhängig von „eigene Dienst-App“, Antwort löst keine Zustimmung aus');
$app = ['client_id' => 'gnc_x']; set_setting('mastodon_oidc_client', 'gnc_x');
t(mstdn_is_app($app) && !mstdn_is_app(['client_id' => 'gnc_y']) && !mstdn_is_app([]), 'nur die Mastodon-App löst die Frage aus');
set_setting('mastodon_oidc_client', '');
t(!mstdn_is_app(['client_id' => '']), 'ohne eingerichtete App nie');

// ---------- Sperrliste (Einstellungen) ----------
t(mstdn_iftas_on() && mstdn_iftas_url() === MSTDN_IFTAS_URL && MSTDN_IFTAS_URL === 'https://about.iftas.org/wp-content/uploads/2025/10/iftas-dni-latest.csv', 'IFTAS-Import: Vorgabe an, Quelle IFTAS');
mstdn_settings_save(['mstdn_ip_days' => '30', 'mstdn_iftas_url' => 'https://example.org/l.csv'], $su);
t(!mstdn_iftas_on() && mstdn_iftas_url() === 'https://example.org/l.csv' && mstdn_ip_days() === 30, 'ausschaltbar, Quelle + Dauer einstellbar');
t(throws(fn() => mstdn_settings_save(['mstdn_ip_days' => '30', 'mstdn_iftas_url' => 'http://example.org/l.csv'], $su)) && throws(fn() => mstdn_settings_save(['mstdn_ip_days' => '30', 'mstdn_iftas_url' => 'https://u:p@example.org/l.csv'], $su)) && throws(fn() => mstdn_settings_save(['mstdn_ip_days' => '0'], $su)), 'Quelle nur https ohne Zugangsdaten; Dauer 1–3650');
mstdn_settings_save(['mstdn_ip_days' => '90', 'mstdn_iftas_on' => '1', 'mstdn_iftas_url' => ''], $su);
t(mstdn_iftas_config() === ['on' => true, 'url' => MSTDN_IFTAS_URL], 'Konfiguration für das Root-Script');

// ---------- Protokoll vom Root-Script ----------
t(mstdn_log(['events' => [['a' => 'iftas', 'd' => "12 neu, 0 aufgehoben\x00\n"], ['a' => 'hack', 'd' => 'x'], ['a' => 'roles', 'd' => 'Owner 1']]]) === 2, 'Protokoll: nur bekannte Ereignisse, Steuerzeichen entfernt');
$d = $db->query("SELECT detail FROM audit_log WHERE action = 'Mastodon: Sperrliste (IFTAS)'")->fetchColumn();
t($d === '12 neu, 0 aufgehoben', 'Protokolltext bereinigt');

// ---------- Verwaltung (Formular) ----------
$html = sv_mstdn_admin_card(true);
t(str_contains($html, 'name="action" value="mstdn_save"') && str_contains($html, 'sz-m') && !str_contains($html, 'disabled'), 'Karte: Einstellungen für RootAdmin');
t(str_contains(sv_mstdn_admin_card(false), 'disabled') && str_contains(sv_mstdn_admin_card(false), 'nur RootAdmins'), 'Karte: ohne RootAdmin nur Anzeige');
$admin = (string)file_get_contents(__DIR__ . '/../../admin.php');
t(str_contains($admin, 'MSTDN_ADMIN_ACTIONS[$act]') && isset(MSTDN_ADMIN_ACTIONS['mstdn_save']), 'admin.php: Aktionen angebunden');

// ---------- Automatische Updates (R8) ----------
t(mstdn_autoup_on() && mstdn_autoup_config() === ['on' => true], 'Auto-Updates: Vorgabe an');
file_put_contents(SV_SUPERUSERS_FILE, strtolower($su['username']) . "\n");
$normal = user_load($ADM);
t(throws(fn() => mstdn_autoup_set(false, $normal), '/RootAdmin/') && mstdn_autoup_on(), 'Auto-Updates: normaler Admin darf nicht ausschalten');
t(roles_is_superuser($su), 'Test-Vorbereitung: Konto ist RootAdmin');
mstdn_settings_save(['mstdn_ip_days' => '90', 'mstdn_iftas_on' => '1'], $su);
t(mstdn_autoup_on(), 'Einstellungen ohne Formular-Marke ändern den Schalter nie');
mstdn_settings_save(['mstdn_ip_days' => '90', 'mstdn_iftas_on' => '1', 'mstdn_autoup_form' => '1'], $su);
t(!mstdn_autoup_on() && mstdn_autoup_config() === ['on' => false], 'Auto-Updates: RootAdmin schaltet aus (Formular, Häkchen fehlt)');
$a = $db->query("SELECT detail, level FROM audit_log WHERE action = 'Mastodon: Automatische Updates' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
t(is_array($a) && str_starts_with($a['detail'], 'aus') && $a['level'] === 'security', 'Auto-Updates: Änderung im Protokoll (security)');
$cnt = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Mastodon: Automatische Updates'")->fetchColumn();
mstdn_autoup_set(false, $su);
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Mastodon: Automatische Updates'")->fetchColumn() === $cnt, 'Auto-Updates: keine Änderung = kein Protokolleintrag');
mstdn_autoup_set(true, MSTDN_ROOT, 'Befehl ghostnode mastodon autoupdate');
t(mstdn_autoup_on(), 'Auto-Updates: Root-Skript kann einschalten (Befehl)');
t(mstdn_log(['events' => [['a' => 'autoup', 'd' => 'Automatisches Update (normal): a → b']]]) === 1
    && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Mastodon: Automatisches Update'")->fetchColumn() === 1, 'Meldung des Root-Skripts landet im Protokoll');
t(mstdn_autoup_last_text(['autoup_last' => 'kritisch', 'autoup_last_at' => 1766000000]) === 'EINGRIFF NÖTIG (' . date('d.m.Y H:i', 1766000000) . ')' && mstdn_autoup_last_text([]) === 'noch kein Update ausgeführt'
    && mstdn_autoup_last_text(['autoup_last' => '<script>']) === 'noch kein Update ausgeführt', 'letzter Lauf: Text nur aus bekannten Kurzwerten');
t(mstdn_autoup_last_text(['autoup_last' => 'konflikt', 'autoup_last_at' => 1766000000]) === 'Konflikt – Lead muss nachziehen (alter Stand läuft) (' . date('d.m.Y H:i', 1766000000) . ')', 'letzter Lauf: Konflikt beim Zusammenführen (Upstream) wird angezeigt');
// Karte: Schalter, Zeilen aus dem Stand des Root-Skripts
$h = sv_mstdn_admin_card(true);
t(str_contains($h, 'name="mstdn_autoup_form"') && str_contains($h, 'name="mstdn_autoup_on"') && str_contains($h, 'checked'), 'Karte: Schalter „Automatische Updates“ (an)');
mstdn_autoup_set(false, $su);
t(!preg_match('/name="mstdn_autoup_on"[^>]* checked/', sv_mstdn_admin_card(true)), 'Karte: Schalter aus');
t(preg_match('/name="mstdn_autoup_on"[^>]* disabled/', sv_mstdn_admin_card(false)) === 1, 'Karte: ohne RootAdmin nur Anzeige (Schalter gesperrt)');
$m = ['installed' => true, 'url' => 'https://social.example.org', 'domain' => 'social.example.org', 'version' => 'v5.0.0', 'source' => 'ghostnode', 'source_tag' => 'ghostsozial-v1.2.3', 'update_check' => false,
      'autoup_last' => 'zurueckgerollt', 'autoup_last_at' => 1766000000];
$card = sv_mastodon_card($m);
t(str_contains($card, 'GhostSozial v1.2.3') && str_contains($card, 'Update-Prüfung') && str_contains($card, 'Letztes automatisches Update') && str_contains($card, 'AUS (Zentrale)') && str_contains($card, 'fehlgeschlagen, zurückgenommen'), 'Karte: Version, Update-Prüfung, Auto-Update-Stand');
$m['source_tag'] = '"><script>'; $m['update_check'] = true;
$card = sv_mastodon_card($m);
t(!str_contains($card, '<script>') && str_contains($card, 'CLOUD Act'), 'Karte: Tag wird nicht ungeprüft ausgegeben; Update-Prüfung an = US-Hinweis');
$m['source'] = 'original'; $card = sv_mastodon_card($m);
t(!str_contains($card, 'Letztes automatisches Update'), 'Karte: Stand der Auto-Updates nur beim GhostNode-Fork');
$tool = (string)file_get_contents(__DIR__ . '/../mastodon-roles.php');
t(str_contains($tool, "'autoup-config'") && str_contains($tool, "'autoup-set'") && str_contains($tool, 'MSTDN_ROOT'), 'tools/mastodon-roles.php: autoup-config + autoup-set');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
