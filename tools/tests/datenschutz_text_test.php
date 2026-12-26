<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Datenschutzerklärung gegen den Code: Zahlen (Fristen, Höchstdauern) aus den Konstanten/Einstellungen, neue Protokoll-Fristen
 * (audit_log: IP nach LOG_IP_KEEP_DAYS leeren, Einträge nach audit_keep_days; Audit-Log-Kette bleibt), Hinweis an den Notizfeldern,
 * keine Namen von 18+-Bereichen im öffentlichen HTML. Nur Testdaten.
 *   php tools/tests/datenschutz_text_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/datenschutz_text_test.php   (Wegwerf-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndstext-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/auth.php';
require $root . '/inc/core/logs.php';
require $root . '/inc/core/tasks.php';
require $root . '/inc/modules/idcheck.php';   // IDC_*, NX_MANUAL_MAX_DAYS
require $root . '/inc/modules/inbox.php';
require $root . '/inc/modules/feedback.php';
require $root . '/inc/modules/marktverkauf.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
foreach (['audit_log', 'event_log', 'admin_audit', 'log_outbox'] as $tb) $db->exec('DELETE FROM ' . $tb);

// ---------- Protokoll-Fristen ----------
t(LOG_IP_KEEP_DAYS === 90, 'IP-Frist im alten Protokoll: 90 Tage (' . $engine . ')');
set_setting('audit_keep_days', '365');
$add = function (string $who, int $daysAgo, string $ip = '203.0.113.7') use ($db) {
    $db->prepare('INSERT INTO audit_log (ts, username, action, ip, agent) VALUES (?, ?, ?, ?, ?)')->execute([date('Y-m-d H:i:s', time() - $daysAgo * 86400), $who, 'Test', $ip, 'TestBrowser/1.0']);
};
$agent = function (string $who) use ($db) { $st = $db->prepare('SELECT agent FROM audit_log WHERE username = ?'); $st->execute([$who]); return $st->fetchColumn(); };
$row = function (string $who) use ($db) { $st = $db->prepare('SELECT ip FROM audit_log WHERE username = ?'); $st->execute([$who]); return $st->fetchColumn(); };
$add('neu', 1); $add('knapp', 88); $add('alt', 92); $add('sehralt', 364); $add('weg', 367);
log_prune_audit();
t($row('neu') === '203.0.113.7' && $row('knapp') === '203.0.113.7', 'IP bis 90 Tage bleibt');
t($row('alt') === '' && $row('sehralt') === '', 'IP nach 90 Tagen geleert, Eintrag bleibt');
t($row('weg') === false, 'Eintrag nach audit_keep_days (365) gelöscht');
t($agent('neu') === 'TestBrowser/1.0' && $agent('knapp') === 'TestBrowser/1.0', 'Browser-Kennung bis 90 Tage bleibt');
t($agent('alt') === '' && $agent('sehralt') === '', 'Browser-Kennung nach 90 Tagen zusammen mit der IP geleert');
$add('nuragent', 95, ''); log_prune_audit();
t($agent('nuragent') === '', 'Browser-Kennung auch ohne IP geleert (z. B. nach Kontolöschung)');
$add('mailneu', 5); $add('mailalt', 95, '127.0.0.1');
$db->exec("UPDATE audit_log SET detail = 'smtp · 203.0.113.9 · 2001:db8:1:2::7 · 12:30:45' WHERE username IN ('mailneu', 'mailalt')"); log_prune_audit();
$det = function (string $who) use ($db) { $st = $db->prepare('SELECT detail FROM audit_log WHERE username = ?'); $st->execute([$who]); return (string)$st->fetchColumn(); };
t($det('mailalt') === 'smtp · 203.0.113.x · 2001:db8:1::/48 · 12:30:45' && str_contains($det('mailneu'), '203.0.113.9'), 'IP im Text (z. B. Mail-Programm) nach 90 Tagen gekürzt, vorher vollständig');
t(log_scrub('Port 2001:db8:aa:1::5 · ::1 · a :: b · 10:05 · v1.2.3') === 'Port 2001:db8:aa::/48 · 0:0:0::/48 · a :: b · 10:05 · v1.2.3', 'Ereignis-/Audit-Log: IPv6 im Text gekürzt, Uhrzeit und Version bleiben');
set_setting('audit_keep_days', '200'); log_prune_audit();
t($row('sehralt') === false && $row('alt') === '', 'Einstellung statt fester Zahl: bei 200 Tagen fällt der 364 Tage alte Eintrag weg');
set_setting('audit_keep_days', '5');
t(log_keep_days() === 30, 'Mindestfrist 30 Tage');
set_setting('audit_keep_days', '365');
$add('aufgabe', 100); tasks_cleanup();
t($row('aufgabe') === '', 'Aufräum-Aufgabe (tasks_cleanup) leert die IP');
require_once $root . '/inc/modules/vrchat.php'; require_once $root . '/inc/modules/d2chat.php';
$vd = vrc_db(); $dd = d2c_db(); $old = time() - 200 * 86400;
foreach ([$old, time()] as $ts) {   // Verbindung getrennt (keine Zeile in accounts): Fristen gelten trotzdem
    $vd->prepare("INSERT INTO feed (user_id, ts, type, vrc_id) VALUES (987654, ?, 'online', 'usr_x')")->execute([$ts]);
    $vd->prepare('INSERT INTO stats (user_id, ts, online, active, total) VALUES (987654, ?, 1, 1, 1)')->execute([$ts]);
    $db->prepare('INSERT INTO tg_replay (h, seen) VALUES (?, ?)')->execute(['h' . $ts, $ts]);
    $db->prepare("INSERT INTO vpn_versuche (user_id, ip, ts, ok, why) VALUES (1, '203.0.113.7', ?, 0, '')")->execute([$ts]);
    $dd->prepare("INSERT INTO msgs (chan, from_id, from_name, body, ts) VALUES ('t', '1', 'n', 'x', ?)")->execute([$ts]);
}
@mkdir(DATA_DIR . '/nexuswarn'); touch(DATA_DIR . '/nexuswarn/rate_alt.php', time() - 90000); touch(DATA_DIR . '/nexuswarn/rate_neu.php');
tasks_cleanup();
$left = [];
foreach ([[$vd, 'feed WHERE user_id = 987654'], [$vd, 'stats WHERE user_id = 987654'], [$db, 'tg_replay'], [$db, 'vpn_versuche'], [$dd, "msgs WHERE chan = 't'"]] as [$x, $q]) $left[] = (int)$x->query('SELECT COUNT(*) FROM ' . $q)->fetchColumn();
t($left === [1, 1, 1, 1, 1], 'Aufräum-Aufgabe: Verlauf/Statistik getrennter Verbindungen, Telegram-Prüfsummen, VPN-Versuche, D2-Chat nach ihrer Frist weg (' . implode(',', $left) . ')');
t(!is_file(DATA_DIR . '/nexuswarn/rate_alt.php') && is_file(DATA_DIR . '/nexuswarn/rate_neu.php'), 'Aufräum-Aufgabe: Bremsen-Dateien nach 24 Std. weg');
$auth = (string)file_get_contents($root . '/inc/core/auth.php');
t(!str_contains($auth, "'-365 days'") && str_contains($auth, 'log_prune_audit()'), 'audit(): keine fest eingetragenen 365 Tage mehr');

// Audit-Log der Verwaltung: Kette → nie kürzen
$old = time() - 2000 * 86400;
log_admin('system', 'Alt 1', ['ts' => $old, 'actor' => 'a']); log_admin('system', 'Alt 2', ['ts' => $old, 'actor' => 'a']); log_admin('system', 'Neu', ['actor' => 'a']);
log_cleanup();
$v = log_audit_verify();
t($v['ok'] && $v['rows'] === 3, 'log_cleanup: Audit-Log bleibt vollständig, Kette gültig');
t(!in_array('ip', db_columns($db, 'admin_audit'), true) && !in_array('ip_part', db_columns($db, 'admin_audit'), true), 'admin_audit hat keine IP-Spalte');

// ---------- Hinweis an den Notizfeldern ----------
$hint = 'Bitte keine Daten aus Ausweisen eintragen (Name, Geburtsdatum, Ausweisnummer).';
foreach (['inc/admin/roles_tab.php' => 1, 'inc/admin/nexus_tabs.php' => 2, 'inc/admin/adultpp_tab.php' => 1] as $f => $min)
    t(substr_count((string)file_get_contents($root . '/' . $f), $hint) === $min, $f . ': Hinweis „keine Ausweisdaten“ am Notizfeld');

// ---------- Seite (als Gast über den eingebauten PHP-Server) ----------
set_setting('audit_keep_days', '222');
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
file_put_contents($tmp . '/router.php', '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . '); $_SERVER["SCRIPT_NAME"] = "/datenschutz.php"; require "datenschutz.php";');
if (!auth_account()) auth_create('owner' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Test');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $tmp . '/router.php'], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$html = (string)@file_get_contents('http://127.0.0.1:' . $port . '/datenschutz.php');
proc_terminate($proc);
t(str_contains($html, 'id="english"') && !preg_match('/Fatal error|Warning:|Notice:|Deprecated:/', $html), 'Seite vollständig, keine PHP-Meldungen');
$text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string)preg_replace('~<(script|style)\b[^>]*>.*?</\1>~s', ' ', $html)), ENT_QUOTES, 'UTF-8'));
$has = fn(string $s) => str_contains($text, $s);

t($has('höchstens ' . NX_MANUAL_MAX_DAYS . ' Tage') && $has('at most ' . NX_MANUAL_MAX_DAYS . ' days') && !$has('höchstens 90 Tage, danach neu'), 'manuelle Freigabe: ' . NX_MANUAL_MAX_DAYS . ' Tage wie NX_MANUAL_MAX_DAYS');
t($has('nur die Besitzerin und RootAdmins') && !$has('nach erneuter Anmeldung') && !$has('ausschließlich die Besitzerin'), 'wer vergibt/prüft: Besitzerin und RootAdmins, Login mit 2FA statt erneuter Abfrage');
t($has('spätestens nach ' . IDC_KEEP_DAYS . ' Tagen ohne Entscheidung') && $has('werden nach ' . IDC_PURGE_DAYS . ' Tagen ganz gelöscht'), 'Ausweis: IDC_KEEP_DAYS / IDC_PURGE_DAYS');
t($has('IP-Adresse und Browser-Kennung werden nach ' . LOG_IP_KEEP_DAYS . ' Tagen geleert, der Eintrag nach 222 Tagen gelöscht') && $has('after 222 days') && !preg_match('/der Eintrag nach (?!222 )\d+ Tagen/u', $text) && !$has('Einträge nach 365 Tagen') && !$has('after 365 days'), 'Protokoll: LOG_IP_KEEP_DAYS und eingestellte Frist');
t($has('wird derzeit nicht automatisch gelöscht'), 'Audit-Log der Verwaltung: ehrlich ohne Frist');
t($has('in der Webseite ' . INBOX_RETENTION_DAYS . ' Tage, Papierkorb ' . INBOX_TRASH_DAYS . ' Tage'), 'Postfach: INBOX_RETENTION_DAYS / INBOX_TRASH_DAYS');
t($has('abgelehnter Einträge ' . FB_SHOT_KEEP_DAYS . ' Tage'), 'Rückmeldungen: FB_SHOT_KEEP_DAYS');
t($has('ruht das Recht nach ' . MSL_MAX_AGE_DAYS . ' Tagen'), 'Verkaufsrecht: MSL_MAX_AGE_DAYS');
$srv = fn(string $f) => (string)file_get_contents($root . '/server/module/' . $f);
t($has('14 Tage, dann gelöscht (Protokollverwaltung des Servers)') && $has('IP-Adressen und ungenutzte Sitzungen 90 Tage') && $has('IP-Adressen 7 Tage, Kopien von Medien fremder Server 90 Tage'), 'Fristen der Server-Dienste genannt');
if (str_contains($srv('04-web.sh'), 'WL_TAGE')) t(str_contains($srv('04-web.sh'), 'WL_TAGE=14') && str_contains($srv('37-mastodon.sh'), 'IP_RETENTION_PERIOD 7776000') && str_contains($srv('71-matrix.sh'), 'MX_IPS_DAYS:-7') && str_contains($srv('71-matrix.sh'), 'MX_RET_REMOTE_DAYS:-90'), 'Fristen der Server-Dienste wie im Server-Skript');
$voice = (string)file_get_contents($root . '/inc/modules/voice.php');
t($has('Protokoll 90 Tage') && str_contains($voice, 'time() - 90 * 86400') && $has('Einmal-Token gelten 2 Minuten') && str_contains($voice, 'const VO_TTL = 120;'), 'GhostVoice: Fristen wie im Code');
require_once $root . '/inc/modules/gcvoice.php';
t($has('höchstens ' . GV_STALE . ' Sekunden') && $has('Befehle ' . intdiv(GV_COMMAND_KEEP, 86400) . ' Tage') && $has('verfallen nach ' . GV_COMMAND_TTL . ' Sekunden') && $has('eine abgelaufene nach ' . intdiv(GV_LOCK_KEEP, 86400) . ' Tagen')
    && $has('at most ' . GV_STALE . ' seconds') && $has('ohne Namen'), 'Sprachräume: Anwesenheit, Befehle, Sperren und Sitzungen am Sprachserver mit den Fristen aus dem Code');
t($has('nach 7 Tagen endgültig entfernt') && str_contains((string)file_get_contents($root . '/server/module/71-matrix.sh'), 'redaction_retention_period: 7d'), 'GhostChat: redaction_retention_period');
foreach (['GhostChat (Matrix)', 'GhostChat-Brücken', 'GhostMail', 'GhostPad', 'GhostVoice', 'GhostServers', 'GhostVPN', 'GhostCloud', 'Social-Bot', 'Meta Platforms', 'Telegram', 'LGBTQIA+', 'Art. 9 Abs. 2 lit. a', 'Verkaufsrecht', 'Rückmeldungen', 'support@'] as $k)
    t($has($k), 'Dienst/Angabe vorhanden: ' . $k);
t(!preg_match('/darkroom|ghoststrip|ghost ?18|18\+-Galerie|ghost18profil|18\+-Räume|18\+-Clubs|Spielzeug|Fernsteuerung im 18/iu', $html), 'keine Namen/Einzelheiten von 18+-Bereichen im öffentlichen HTML');
t(!preg_match('/darkroom|ghoststrip|ghost ?18/iu', (string)file_get_contents($root . '/assets/js/site-dict.js') . (string)preg_replace('~^//.*$~m', '', (string)file_get_contents($root . '/assets/i18n/site.tsv'))), 'keine Namen von 18+-Bereichen im öffentlichen Wörterbuch');
t(!preg_match('/[A-Za-z0-9._%+-]+@(?!ghostnode\b)[A-Za-z0-9-]+\.[A-Za-z]{2,}/', $text), 'keine E-Mail-Adresse auf der Seite');

// GhostLinks: Symbol der Ziel-Webseite und Artikel nachschlagen
require_once $root . '/inc/modules/gl_favicon.php';
require_once $root . '/inc/modules/gl_article.php';
t(str_contains($html, 'oder von der Adresse, die sie dafür angibt') && str_contains($html, 'z. B. ein CDN'), 'GhostLinks: Symbol kann von einem anderen Anbieter kommen (CDN)');
t(str_contains($html, 'höchstens ' . (GL_FAV_OK / 86400) . ' Tage, ein Fehlschlag ' . (GL_FAV_FAIL / 86400) . ' Tag') && GL_ART_FOUND === 30 * 86400 && GL_ART_MISSING === 86400 && isset(TASKS['glcache']), 'GhostLinks: Fristen wie im Code, Aufräum-Aufgabe vorhanden');

set_setting('audit_keep_days', '365');
rmrf($tmp);
echo "\n$n Tests, $fails Fehler ($engine)\n";
exit($fails ? 1 : 0);
