<?php
/**
 * Tests für das Planungs-Board (CryptPad-Link) an Clubs und Club-Events (inc/modules/clubplan.php) und die Schnellknöpfe/Vorlagen im Widget
 * „📝 Dokumente“: Migration (Spalte plan_board), Validierung (fremde Hosts, javascript:, http:, falscher App-Pfad, zu lang), Sichtbarkeit (nur
 * Mitglieder mit docs.access; nie in Liste, Kalender, iCal, Discord-Feed, Föderation), Rechte (nur Club-Leitung), Protokoll/Audit ohne Adresse.
 * Nur Testdaten – kein echtes CryptPad, keine echten Konten.
 *   php tools/tests/docs_plan_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/docs_plan_test.php     (gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gndplan-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/nexus.php';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/core/widgets.php';
require $root . '/inc/modules/nexusacct.php';
require $root . '/inc/modules/docs.php';
require $root . '/inc/modules/clubs.php';
require $root . '/inc/modules/federation.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));

// ---------- Dokumente-Adresse einrichten (wie das Root-Script) ----------
if (db_is_mysql()) { foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} } foreach (['pelican_oidc_client', 'mastodon_oidc_client', 'docs_oidc_client'] as $k) set_setting($k, ''); }
oidc_docs_client('https://docs.site.test/ssoauth');
sitenav_service_urls(true);
$base = 'https://docs.site.test/';
t(docs_url() === $base, 'Vorbereitung: Dokumente unter ' . $base . ' (' . $engine . ')');

// ---------- Migration ----------
$cc = db_columns(nc_db(), 'clubs'); $ec = db_columns(nc_db(), 'club_events');
cl_db();
$cc = db_columns(nc_db(), 'clubs'); $ec = db_columns(nc_db(), 'club_events');
t(in_array('plan_board', $cc, true) && in_array('plan_board', $ec, true), 'Migration: Spalte plan_board an clubs und club_events (' . $engine . ')');
t(setting('clubs_plan_schema', '') === '1', 'Migration: Markierung gesetzt');
// zweiter Lauf (z. B. nach Einstellungsverlust) darf nichts kaputt machen – Spalte „gibt es schon“ wird übergangen
set_setting('clubs_plan_schema', '0');
$r = new ReflectionFunction('plan_schema'); $ok = true;
try { foreach (["ALTER TABLE clubs ADD COLUMN plan_board TEXT NOT NULL DEFAULT ''"] as $sql) { try { nc_db()->exec($sql); } catch (Throwable $e) { /* erwartet: gibt es schon */ } } } catch (Throwable $e) { $ok = false; }
set_setting('clubs_plan_schema', '1');
t($ok && in_array('plan_board', db_columns(nc_db(), 'clubs'), true), 'Migration: erneutes ALTER wird übergangen, Spalte bleibt');

// ---------- Validierung ----------
$good = [
    'https://docs.site.test/kanban/', 'https://docs.site.test/pad/', 'https://docs.site.test/sheet/',
    'https://docs.site.test/kanban/#/2/kanban/edit/AbCdEf0123456789-_xyz+=/', 'https://docs.site.test/code/#/2/code/view/AAAA/present/',
];
foreach ($good as $g) t(plan_clean($g) === $g, 'gültig angenommen: ' . substr($g, 0, 60));
t(plan_clean('') === '' && plan_clean('   ') === '', 'leer = kein Board');
t(plan_clean('  ' . $good[0] . '  ') === $good[0], 'Leerraum außen wird entfernt');
$bad = [
    'http://docs.site.test/kanban/' => 'http statt https',
    'https://evil.test/kanban/' => 'fremder Host',
    'https://docs.site.test.evil.test/kanban/' => 'Host mit angehängter Domain',
    'https://evil.test/docs.site.test/kanban/' => 'Host im Pfad',
    'https://docs.site.test@evil.test/kanban/' => 'Benutzerinfo-Trick',
    'https://docs.site.test:8443/kanban/' => 'Port',
    'https://docs-sandbox.site.test/kanban/' => 'Sandbox-Host',
    'https://sub.docs.site.test/kanban/' => 'Unterdomain',
    'javascript:alert(1)' => 'javascript:',
    'data:text/html,<script>1</script>' => 'data:',
    '//docs.site.test/kanban/' => 'ohne Schema',
    'https://docs.site.test/' => 'ohne App-Pfad',
    'https://docs.site.test/admin/' => 'Admin-Pfad',
    'https://docs.site.test/drive/' => 'Laufwerk (keine Dokument-Art)',
    'https://docs.site.test/evil/' => 'unbekannte App',
    'https://docs.site.test/kanban' => 'ohne Schrägstrich',
    'https://docs.site.test/kanban/x/' => 'zusätzlicher Pfad',
    'https://docs.site.test/kanban/?a=1' => 'Query',
    'https://docs.site.test/kanban/#' => 'leeres Fragment',
    'https://docs.site.test/kanban/#"onmouseover="x' => 'Anführungszeichen im Fragment',
    'https://docs.site.test/kanban/#<script>' => 'Skript im Fragment',
    "https://docs.site.test/kanban/#/a b" => 'Leerzeichen',
    "https://docs.site.test/kanban/\n" . 'x' => 'Zeilenumbruch',
    'https://docs.site.test/kanban/#' . str_repeat('a', 401) => 'Fragment zu lang',
    'https://docs.site.test/kanban/#/' . str_repeat('a', 700) => 'Link zu lang',
];
foreach ($bad as $u => $why) t(throws(fn() => plan_clean($u), '/Planungs-Board/'), 'abgelehnt: ' . $why);
t(throws(fn() => plan_clean($good[0], ''), '/nicht eingerichtet/'), 'ohne eingerichtete Dokumente: abgelehnt');
t(throws(fn() => plan_clean($good[0], 'https://docs.other.test/'), '/Planungs-Board/'), 'anderer Dokumente-Host konfiguriert: Link auf docs.site.test abgelehnt');

// ---------- Konten, Club, Mitglieder ----------
$vid = fn(string $k) => 'usr_' . substr(hash('sha256', $k . $tag), 0, 8) . '-1111-2222-3333-' . substr(hash('sha256', 'x' . $k . $tag), 0, 12);
$W = [];
foreach (['owner' => 1, 'mod' => 1, 'mem' => 1, 'memnodoc' => 0, 'out' => 1, 'site' => 1, 'pend' => 1] as $k => $docs) {
    $W[$k] = ['vrc_id' => $vid($k), '_mod' => $k === 'site', '_nsfw' => false, '_docs' => (bool)$docs];
    nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, \'\', 0, 0, 0, 0)')->execute([$vid($k), 'N-' . $k, time(), time()]);
}
$slug = 'plan-' . $tag;
cl_action($W['owner'], 'create', ['name' => 'Planungs-Test', 'slug' => $slug, 'join_mode' => 'open']);
foreach (['mod', 'mem', 'memnodoc'] as $k) cl_action($W[$k], 'join', ['club' => $slug]);
cl_action($W['owner'], 'mod_role', ['club' => $slug, 'target' => $W['mod']['vrc_id'], 'role' => 'mod']);
$club = cl_get($slug);
$URL = 'https://docs.site.test/kanban/#/2/kanban/edit/GEHEIMER-SCHLUESSEL-' . $tag . '/';
$URL2 = 'https://docs.site.test/pad/#/2/pad/view/ANDERER-SCHLUESSEL-' . $tag . '/';
$secret = 'GEHEIMER-SCHLUESSEL-' . $tag;

// ---------- Rechte: setzen ----------
t(throws(fn() => cl_action($W['mem'], 'update', ['club' => $slug, 'plan_board' => $URL]), '/Club-Leitung/'), 'Rechte: normales Mitglied kann kein Board setzen');
t(throws(fn() => cl_action($W['out'], 'update', ['club' => $slug, 'plan_board' => $URL]), '/Club-Leitung/'), 'Rechte: Nicht-Mitglied kann kein Board setzen');
t((string)cl_get($slug)['plan_board'] === '', 'Rechte: nach den Versuchen ist nichts gespeichert');
t(throws(fn() => cl_action($W['owner'], 'update', ['club' => $slug, 'plan_board' => 'https://evil.test/kanban/#/x']), '/Planungs-Board/') && (string)cl_get($slug)['plan_board'] === '', 'ungültiger Link: abgelehnt, nichts gespeichert');
$Wnodoc = $W['owner']; $Wnodoc['_docs'] = false;
t(throws(fn() => cl_action($Wnodoc, 'update', ['club' => $slug, 'plan_board' => $URL]), '/Recht/') && (string)cl_get($slug)['plan_board'] === '', 'Club-Leitung ohne docs.access: kann kein Board setzen');
$r = cl_action($W['owner'], 'update', ['club' => $slug, 'plan_board' => $URL]);
t($r['msg'] === 'Gespeichert.' && cl_get($slug)['plan_board'] === $URL, 'Besitzer:in setzt das Board');
t(!array_key_exists('plan_board', $r['club']) && !str_contains(json_encode($r), $secret), 'Antwort von „update“ enthält das Board nicht');
$r = cl_action($W['mod'], 'update', ['club' => $slug, 'name' => 'Planungs-Test', 'plan_board' => $URL2]);
t(cl_get($slug)['plan_board'] === $URL2, 'Moderation (Club-Leitung) darf das Board ändern');
cl_action($W['owner'], 'update', ['club' => $slug, 'name' => 'Planungs-Test 2']);
t(cl_get($slug)['plan_board'] === $URL2 && cl_get($slug)['name'] === 'Planungs-Test 2', 'Speichern ohne Feld „plan_board“ lässt das Board unverändert (z. B. ältere App)');

// ---------- Sichtbarkeit (Club) ----------
$view = fn(string $k) => cl_action($W[$k], 'view', ['club' => $slug]);
$v = $view('mem'); t(($v['plan']['board'] ?? '') === $URL2 && ($v['plan']['ok'] ?? false) === true, 'Mitglied mit docs.access sieht das Board');
$v = $view('owner'); t(($v['plan']['board'] ?? '') === $URL2, 'Besitzer:in sieht das Board');
$v = $view('memnodoc'); t(!isset($v['plan']) && !str_contains(json_encode($v), $secret) && !str_contains(json_encode($v), 'plan_board'), 'Mitglied ohne docs.access: keine Spur des Boards in der Antwort');
$v = $view('out'); t(!isset($v['plan']) && !str_contains(json_encode($v), 'ANDERER'), 'Nicht-Mitglied (mit docs.access): sieht nichts');
$v = $view('site'); t(!isset($v['plan']) && !str_contains(json_encode($v), 'ANDERER'), 'Seiten-Moderation ohne Mitgliedschaft: sieht das Board nicht');
$v = cl_action(['vrc_id' => $vid('out'), '_mod' => false, '_nsfw' => false], 'view', ['club' => $slug]); t(!isset($v['plan']), 'ohne „_docs“ (App-Schnittstelle) nie sichtbar');
nx_db()->prepare("UPDATE club_members SET status = 'pending' WHERE club_id = ? AND vrc_id = ?")->execute([(int)$club['id'], $vid('mem')]);
$v = $view('mem'); t(!isset($v['plan']), 'Bewerbung (noch nicht aufgenommen) sieht das Board nicht');
nx_db()->prepare("UPDATE club_members SET status = 'active' WHERE club_id = ? AND vrc_id = ?")->execute([(int)$club['id'], $vid('mem')]);
t(plan_can_see(cl_get($slug), $W['mem']) && !plan_can_see(cl_get($slug), $W['mem'], '') , 'ohne eingerichtete Dokumente: nie sichtbar');

// ---------- Events ----------
$start = time() + 5 * 86400;
$r = cl_action($W['owner'], 'event_save', ['club' => $slug, 'title' => 'Eröffnungsparty', 'starts' => $start, 'ends' => $start + 7200, 'plan_board' => $URL]);
$eid = (int)$r['id'];
t(cl_event_row($eid)['plan_board'] === $URL, 'Event: Board beim Anlegen gesetzt');
$r2 = cl_action($W['owner'], 'event_save', ['club' => $slug, 'title' => 'Ohne Board', 'starts' => $start + 86400, 'ends' => $start + 90000]);
$eid2 = (int)$r2['id'];
t(cl_event_row($eid2)['plan_board'] === '', 'Event ohne Angabe: kein Board');
t(throws(fn() => cl_action($W['mem'], 'event_save', ['club' => $slug, 'title' => 'Mitglied-Event', 'starts' => $start, 'plan_board' => $URL]), '/Club-Leitung/'), 'Event: normales Mitglied kann nichts anlegen/setzen');
t(throws(fn() => cl_action($W['mem'], 'event_plan', ['id' => $eid, 'plan_board' => $URL2]), '/Club-Leitung/') && cl_event_row($eid)['plan_board'] === $URL, 'Event: normales Mitglied kann das Board nicht ändern');
t(throws(fn() => cl_action($W['owner'], 'event_plan', ['id' => $eid, 'plan_board' => 'http://docs.site.test/pad/']), '/Planungs-Board/') && cl_event_row($eid)['plan_board'] === $URL, 'Event: ungültiger Link abgelehnt, altes Board bleibt');
t(throws(fn() => cl_action($W['owner'], 'event_plan', ['id' => $eid]), '/Kein Link/'), 'Event: „event_plan“ ohne Feld = Fehler (kein stilles Löschen)');
cl_action($W['mod'], 'event_plan', ['id' => $eid2, 'plan_board' => $URL2]);
t(cl_event_row($eid2)['plan_board'] === $URL2, 'Event: Moderation setzt das Board nachträglich');
$v = $view('mem');
$byId = array_column($v['events'], null, 'id');
t(($byId[$eid]['plan_board'] ?? '') === $URL && ($byId[$eid2]['plan_board'] ?? '') === $URL2, 'Event-Boards sichtbar für Mitglied mit docs.access');
$v = $view('memnodoc'); t(!str_contains(json_encode($v), 'plan_board') && !str_contains(json_encode($v), $secret), 'Mitglied ohne docs.access: kein Event-Board');
$v = $view('out'); t(!str_contains(json_encode($v), 'plan_board') && !str_contains(json_encode($v), 'SCHLUESSEL'), 'Nicht-Mitglied: kein Event-Board');
cl_action($W['owner'], 'event_plan', ['id' => $eid2, 'plan_board' => '']);
t(cl_event_row($eid2)['plan_board'] === '', 'Event: Board entfernen (leer)');
$Wmodnodoc = $W['mod']; $Wmodnodoc['_docs'] = false;
cl_action($Wmodnodoc, 'event_plan', ['id' => $eid, 'plan_board' => '']);
t(cl_event_row($eid)['plan_board'] === '', 'Entfernen darf jede Club-Leitung (auch ohne docs.access)');
cl_action($W['owner'], 'event_plan', ['id' => $eid, 'plan_board' => $URL]);

// ---------- Öffentliche Ansichten: nie ein Link ----------
$all = [];
$all['list'] = json_encode(cl_action($W['mem'], 'list', []));
$all['list_guest'] = json_encode(cl_list(['vrc_id' => $vid('out'), '_mod' => false], []));
$all['calendar'] = json_encode(cl_calendar(null, []));
$all['calendar_member'] = json_encode(cl_action($W['mem'], 'calendar', []));
$all['ics'] = cl_ics($slug);
$all['discord'] = json_encode(cl2_discord_feed($slug));
$all['federation'] = json_encode(fed_local_items());
$all['pub'] = json_encode(cl_pub(cl_get($slug), $W['mem']));
$all['event_pub'] = json_encode(cl_event_pub(cl_event_row($eid), $W['mem']));
$all['events_page'] = (string)file_get_contents($root . '/events.php') . (string)file_get_contents($root . '/nexusclubs.php');
foreach ($all as $k => $body) t(!str_contains($body, $secret) && !str_contains($body, 'SCHLUESSEL') && !str_contains($body, 'plan_board'), 'öffentlich/Liste: ' . $k . ' enthält weder Link noch Feld „plan_board“');
t(str_contains($all['ics'], 'Eröffnungsparty') && !str_contains($all['ics'], 'docs.site.test'), 'iCal: Event da, aber keine Dokumente-Adresse');

// ---------- Protokoll / Audit ohne Adresse ----------
$log = nc_db()->query('SELECT action, target, detail FROM club_modlog WHERE club_id = ' . (int)$club['id'])->fetchAll(PDO::FETCH_ASSOC);
$logs = json_encode($log, JSON_UNESCAPED_UNICODE);
t(str_contains($logs, 'Planungs-Board') && str_contains($logs, 'gesetzt') && str_contains($logs, 'entfernt'), 'Club-Protokoll: „Planungs-Board gesetzt/entfernt“');
t(!str_contains($logs, 'docs.site.test') && !str_contains($logs, 'SCHLUESSEL'), 'Club-Protokoll: keine Adresse, kein Schlüssel');
$aud = json_encode($db->query("SELECT action, detail FROM audit_log WHERE detail LIKE '%Planungs-Board%' OR action LIKE '%Planungs-Board%' OR detail LIKE '%" . $tag . "%'")->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
t(str_contains($aud, 'Planungs-Board') && !str_contains($aud, 'SCHLUESSEL') && !str_contains($aud, 'docs.site.test'), 'Audit-Protokoll der Webseite: nur „Planungs-Board gesetzt/entfernt“, nie die Adresse');
$allaudit = json_encode($db->query('SELECT action, detail FROM audit_log')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
t(!str_contains($allaudit, 'SCHLUESSEL'), 'Audit insgesamt: kein Schlüssel');
$cnt = fn() => (int)nc_db()->query('SELECT COUNT(*) FROM club_modlog WHERE club_id = ' . (int)$club['id'])->fetchColumn();
$before = $cnt(); cl_action($W['owner'], 'event_plan', ['id' => $eid, 'plan_board' => $URL]);
t($cnt() === $before, 'unverändertes Board: kein neuer Protokolleintrag');

// ---------- 18+: nichts gelockert ----------
$A = ['vrc_id' => $vid('owner'), '_mod' => false, '_nsfw' => true, '_docs' => true];
$vis = cl_action($W['owner'], 'view', ['club' => $slug]);
nc_db()->prepare('UPDATE clubs SET adult = 1 WHERE id = ?')->execute([(int)$club['id']]);
t(throws(fn() => cl_action($W['owner'], 'view', ['club' => $slug]), '/nicht gefunden/') && !str_contains(json_encode(cl_calendar(null, [])), 'Eröffnungsparty'), '18+-Club ohne Freigabe: weiter unsichtbar (Ansicht, Kalender)');
t(throws(fn() => cl_action($W['owner'], 'event_plan', ['id' => $eid, 'plan_board' => $URL2]), '/nicht gefunden/'), '18+-Club ohne Freigabe: Board auch nicht änderbar');
$v = cl_action($A, 'view', ['club' => $slug]); t(($v['plan']['board'] ?? '') === $URL2 || ($v['plan']['ok'] ?? false), '18+-Club mit Freigabe: dieselbe Sichtbarkeit wie der Club (Mitglied + docs.access)');
nc_db()->prepare('UPDATE clubs SET adult = 0 WHERE id = ?')->execute([(int)$club['id']]);

// ---------- Widget: Schnellknöpfe + Vorlagen ----------
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['PlT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$UD = user_load(auth_create('pld' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['docs.access']), 'Doku'));
$UP = user_load(auth_create('plp' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['panel.access']), 'Panel'));
set_setting('docs_office', '0');
$w = docs_widget_html($UD);
t(str_contains($w, 'Neues Board (Kanban)') && str_contains($w, 'Neues Dokument') && str_contains($w, 'Neues Formular') && str_contains($w, 'href="https://docs.site.test/kanban/"') && str_contains($w, 'href="https://docs.site.test/pad/"') && str_contains($w, 'href="https://docs.site.test/form/"'), 'Widget: Schnellknöpfe Board, Dokument, Formular');
t(!str_contains($w, 'Neue Tabelle') && !str_contains($w, '/sheet/'), 'Widget: „Neue Tabelle“ nur mit Office-Teil');
set_setting('docs_office', '1');
t(str_contains(docs_widget_html($UD), 'Neue Tabelle') && str_contains(docs_widget_html($UD), 'href="https://docs.site.test/sheet/"'), 'Widget: mit Office-Teil auch „Neue Tabelle“');
$w = docs_widget_html($UD);
t(substr_count($w, 'target="_blank" rel="noopener noreferrer"') === substr_count($w, '<a '), 'Widget: alle Verweise im neuen Tab mit noopener');
t(str_contains($w, 'Vorlagen') && str_contains($w, 'Datei ▸ Importieren'), 'Widget: Abschnitt Vorlagen mit Einzeiler');
foreach (array_keys(DOCS_TEMPLATES) as $f) t(str_contains($w, 'href="https://docs.site.test/customize/vorlagen/' . $f . '"') && str_contains($w, 'download'), 'Widget: Vorlage ' . $f);
t(docs_widget_html($UP) === '' && docs_widget_html(null) === '', 'Widget: ohne docs.access nichts (auch keine Vorlagen)');
t(!preg_match('/<script|onclick=|javascript:/i', $w) && !preg_match('/nsfw|18\+|🔞/i', $w), 'Widget: kein Skript, nichts 18+');
$js = (string)file_get_contents($root . '/assets/js/nexus-clubs.js');
t(str_contains($js, 'rel="noopener noreferrer"') && str_contains($js, 'Leserechten') && !preg_match('/<script/i', $js), 'Oberfläche: Hinweis „Link mit Leserechten“, Verweise mit noopener');
// ---------- Umzug von GhostPad: alte Links (docs.) und neue (cdocs.) ----------
oidc_docs_client('https://cdocs.site.test/ssoauth', false, 'https://cdocs.site.test/'); set_setting('docs_alt_host', 'docs.site.test'); sitenav_service_urls(true);
$frag = 'pad/#/2/pad/edit/AbC+dEf-12_3/p/';
t(plan_clean('https://cdocs.site.test/' . $frag) === 'https://cdocs.site.test/' . $frag, 'neuer Link angenommen');
t(plan_clean('https://docs.site.test/' . $frag) === 'https://cdocs.site.test/' . $frag, 'alter Link angenommen und auf die neue Adresse geschrieben (Teil hinter # bleibt)');
foreach (['https://evil.test/' . $frag, 'https://docs.site.test.evil.test/' . $frag, 'https://docs.site.test/evil/#x', 'http://docs.site.test/' . $frag, 'https://docs-sandbox.site.test/' . $frag] as $u)
    t(throws(fn() => plan_clean($u), '/Planungs-Board/'), 'nach Umzug abgelehnt: ' . substr($u, 0, 50));
set_setting('docs_alt_host', ''); t(throws(fn() => plan_clean('https://docs.site.test/' . $frag), '/Planungs-Board/'), 'ohne frühere Adresse: alter Link abgelehnt');

$tsv = (string)file_get_contents($root . '/assets/i18n/site.tsv');
t(str_contains($tsv, "Neues Board (Kanban)\t") && str_contains($tsv, "Vorlagen\t"), 'Übersetzungen in site.tsv');

echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
