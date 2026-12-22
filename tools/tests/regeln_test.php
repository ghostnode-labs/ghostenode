<?php
require_once __DIR__ . '/_2fa.php';   // 🔐 2026-12-19: 2FA-Anmeldung statt sv_stepup
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die 📜 Regel-Zentrale (inc/modules/regeln.php, inc/admin/regeln_tab.php, regeln.php, regeln18.php, tools/regeln.php,
 * siteapi „rules.get“ in inc/modules/botapi.php, Auftrag „regeln“ in server_tab.php + Agent): Migration + Recht, Fassungen/Vergleich/Zurückholen,
 * 18+ nur Besitzerin/RootAdmin mit 2FA-Anmeldung + 🔞 18+-Moderator, ohne erneute Abfrage (nie während Not-Aus), JSON-Prüfung der Grok-Texte, Schutzsatz per Code, Grenzprüfung (Mastodon 300,
 * Pixelfed 30 / 5–1000), Trennung: 18+ NIE an jugendfreie Ziele (Export, Bot, Seite, Auftrag), Regeltext nie im Auftrag, Stand je Ziel.
 *   php tools/tests/regeln_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/regeln_test.php (MySQL/MariaDB-Testdatenbank)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnrz-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent'); mkdir(SV_DIR . '/requests', 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/admin/regeln_tab.php';
require_once $root . '/inc/modules/botapi.php';
require_once $root . '/inc/admin/nav.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
foreach (['server_stepup' => '0', 'discord_nsfw_off' => '', 'maintenance' => '0'] as $k => $v) set_setting($k, $v);
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['RzT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; test_2fa_off(); unset($_SESSION['rz18_draft']); return current_user(true); };
$stepup = function () { $u = current_user(); test_2fa_session((int)$u['id']); };
$nsfwLog = fn(string $a) => (int)$db->query("SELECT COUNT(*) FROM event_log WHERE nsfw = 1 AND action = " . $db->quote($a))->fetchColumn();

try {
// ---------- Migration + Recht
t((int)$db->query("SELECT COUNT(*) FROM rules_sets")->fetchColumn() >= 0 && (int)$db->query("SELECT COUNT(*) FROM rules_items")->fetchColumn() >= 0
  && (int)$db->query("SELECT COUNT(*) FROM rules_dist")->fetchColumn() >= 0, 'Migration 17: rules_sets, rules_items, rules_dist (' . $engine . ')');
t(SITE_SCHEMA_VERSION >= 17 && isset(PERMISSIONS['rules.manage']) && isset(ROLE_PERM_TITLES['rules.manage']) && !in_array('rules.manage', ROLE_NSFW_PERMS, true), 'Recht rules.manage (SFW, Kurztitel, kein 18+-Recht)');
t(isset(RZ_ADMIN_TABS['regeln']) && RZ_ADMIN_TABS['regeln'][2] === 'rules.manage' && in_array('regeln', ADMIN_NAV_GROUPS['content'][2], true), 'Reiter „📜 Regeln“ im Menü „Inhalte & Seiten“');
$admin = (string)file_get_contents($root . '/admin.php');
t(str_contains($admin, 'RZ_ADMIN_ACTIONS') && str_contains($admin, 'admin_rz_post(') && str_contains($admin, 'admin_rz_view()') && str_contains($admin, 'RZ_ADMIN_TABS'), 'admin.php: Aktionen (guard_post mit Recht), Ansicht, Reiter');

// ---------- Invariante: jugendfreie Ziele haben nur jugendfreie Quellen
$inv = true;
foreach (RZ_ZIELE as $z => [, $r18, $src]) foreach ($src as [, $b]) if (!$r18 && $b !== 'sfw') $inv = false;
t($inv && !RZ_ZIELE['mastodon'][1] && !RZ_ZIELE['pixelfed'][1] && !RZ_ZIELE['matrix'][1] && !RZ_ZIELE['discord'][1] && !RZ_ZIELE['webseite'][1] && RZ_ZIELE['darkroom'][1] && RZ_ZIELE['matrix18'][1],
  'Ziele: jugendfreie Ziele nur mit sfw-Quellen, 18+ nur GhostStrip/🔞-Räume/Bot-18/regeln18');

// ---------- Konten
$first = auth_create('rzown' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
$OWN = (int)(auth_account()['id'] ?? $first);
$ED = auth_create('rzed' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'rules.manage']), 'Regel-Team');
$EDSYS = auth_create('rzsys' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'rules.manage', 'system.manage']), 'Regel-Team mit System');
$NO = auth_create('rzno' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access']), 'ohne Recht');
file_put_contents(SV_SUPERUSERS_FILE, '@' . user_load($OWN)['username'] . "\n");

// ---------- Vorgaben
$a0 = rz_set('allgemein', 'sfw');
t($a0['version'] === 0 && count($a0['items']) >= 5 && str_contains(json_encode($a0['items'], JSON_UNESCAPED_UNICODE), 'Respekt'), 'Vorgabe: allgemeiner Teil (Fassung 0)');
$t18 = rz18_texts();
t(str_contains($t18['a18_einvernehmen'], 'Frag vorher') && $t18['strip_inhalte'] === '' && $t18['pp_worum'] === '' && count($t18) === count(RZ_18_KEYS), '18+-Vorgabe: bisherige Regeln (a94_rules), neue Schlüssel leer');

// ---------- jugendfrei speichern
$login($NO);
t(throws(fn() => admin_rz_post('rz_save', ['dienst' => 'allgemein', 'r_text' => ['x']]), '/rules\.manage/'), 'ohne Recht rules.manage → abgelehnt');
$login($ED);
$in = ['dienst' => 'allgemein', 'r_icon' => ['🤝', '🚫', ''], 'r_titel' => ['Respekt', 'Kein Hass', ''], 'r_text' => ["Sei nett <b>zu</b> allen.", 'Kein Hass.', ''], 'r_hint' => ['', '', ''], 'notiz' => 'erste'];
$msg = admin_rz_post('rz_save', $in);
$a1 = rz_set('allgemein', 'sfw');
t($a1['version'] === 1 && count($a1['items']) === 2 && $a1['items'][0]['text'] === 'Sei nett <b>zu</b> allen.' && str_contains($msg, 'Fassung 1'), 'Speichern → Fassung 1 (leere Zeile entfernt)');
t(str_contains(admin_rz_post('rz_save', $in), 'Unverändert') && rz_set('allgemein', 'sfw')['version'] === 1, 'unverändert → keine neue Fassung');
t((int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Regeln: gespeichert'")->fetchColumn() >= 1, 'Audit „Regeln: gespeichert“');
$in2 = $in; $in2['r_text'][1] = 'Kein Hass, keine Hetze.';
admin_rz_post('rz_save', $in2);
t(rz_set('allgemein', 'sfw')['version'] === 2 && (int)$db->query("SELECT COUNT(*) FROM rules_sets WHERE dienst = 'allgemein' AND bereich = 'sfw' AND status = 'aktiv'")->fetchColumn() === 1, 'Fassung 2, genau eine aktiv');
$d = rz_diff(rz_version_items('allgemein', 'sfw', 1), rz_set('allgemein', 'sfw')['items']);
t(count($d) === 2 && $d[0][0] === '-' && str_contains($d[1][1], 'keine Hetze'), 'Vergleich: alt − / neu +');
admin_rz_post('rz_restore', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'version' => 1]);
$a3 = rz_set('allgemein', 'sfw');
t($a3['version'] === 3 && $a3['items'][1]['text'] === 'Kein Hass.', 'Zurückholen: Fassung 1 als Fassung 3');
t(throws(fn() => admin_rz_post('rz_save', ['dienst' => 'allgemein', 'r_text' => [str_repeat('x', RZ_MAX_TEXT + 5)]]), '/zu lang/') && throws(fn() => admin_rz_post('rz_save', ['dienst' => 'darkroom', 'r_text' => ['x']]), '/Unbekannt/')
  && throws(fn() => admin_rz_post('rz_save', ['dienst' => 'allgemein', 'r_text' => ['']]), '/mindestens eine/'), 'Prüfung: zu lang, Darkroom nie als SFW-Satz, allgemein nie leer');
$p = current_user(); $p['preview'] = 2;
t(throws(fn() => admin_rz_post('rz_save', $in, $p), '/Ansicht als Rolle/'), 'nicht während „Ansicht als Rolle“');
admin_rz_post('rz_save', ['dienst' => 'mastodon', 'r_titel' => ['Lang'], 'r_text' => [str_repeat('Wort ', 80) . 'Ende.'], 'r_hint' => ['Extra']]);

// ---------- 18+ nur Besitzerin + Passwort/2FA, nie bei Not-Aus
$MARK = 'GEHEIM18-' . bin2hex(random_bytes(4));
$before = $nsfwLog('Regeln 18+: Texte speichern abgelehnt');
$login($EDSYS); $stepup();
t(throws(fn() => admin_rz_post('rz18_form', ['t' => ['strip_inhalte' => $MARK]]), '/nur die Besitzerin/') && rz18_texts()['strip_inhalte'] === '' && $nsfwLog('Regeln 18+: Texte speichern abgelehnt') === $before + 1,
  'Regel-Team (auch RootAdmin-nah mit system.manage): 18+ abgelehnt + 18+-Protokoll');
t(throws(fn() => admin_rz_post('rz18_check', ['json' => '{"strip_inhalte":"x"}']), '/nur die Besitzerin/') && !isset($_SESSION['rz18_draft']), 'JSON-Vorschau: nur die Besitzerin');
$login($OWN);
t(throws(fn() => admin_rz_post('rz18_form', ['t' => ['strip_inhalte' => $MARK]]), '/ohne zweiten Faktor|Zwei-Faktor/') && rz18_texts()['strip_inhalte'] === '', 'Besitzerin ohne Passwort + 2FA → abgelehnt');
$stepup();
set_setting('discord_nsfw_off', '1');
t(throws(fn() => admin_rz_post('rz18_form', ['t' => ['strip_inhalte' => $MARK]]), '/Not-Aus/') && rz_compose('darkroom') === [] && rz_compose('matrix18') === [], 'Not-Aus: 18+ gesperrt, 18+-Ziele leer');
set_setting('discord_nsfw_off', '');
// JSON prüfen
t(throws(fn() => rz18_parse_json('{"a18_alter":"x","boese":"y"}'), '/Unbekannte Schlüssel: boese/') && throws(fn() => rz18_parse_json('{"a18_alter":["x"]}'), '/nur Text/')
  && throws(fn() => rz18_parse_json('["a"]'), '/JSON-Objekt/') && throws(fn() => rz18_parse_json('kaputt')) && throws(fn() => rz18_parse_json('{"a18_alter":"' . str_repeat('y', RZ_MAX_TEXT + 1) . '"}'), '/zu lang/')
  && throws(fn() => rz18_parse_json(str_repeat(' ', RZ_MAX_JSON + 1))), 'JSON: unbekannte Schlüssel, kein Text, keine Liste, kaputt, zu lang → abgelehnt');
t(rz18_parse_json("```json\n{\"strip_inhalte\": \"A\\u0007B\"}\n```") === ['strip_inhalte' => 'AB'], 'JSON: Code-Block von Grok erlaubt, Steuerzeichen entfernt');
$msg = admin_rz_post('rz18_check', ['json' => json_encode(['strip_inhalte' => $MARK . ' <script>alert(1)</script>', 'chat18_verhalten' => 'Freundlich bleiben. ' . $MARK, 'pp_worum' => 'Kink ' . $MARK])]);
t(str_contains($msg, 'Geprüft: 3') && rz18_texts()['strip_inhalte'] === '' && isset($_SESSION['rz18_draft']), 'Prüfen → Vorschau (noch nicht gespeichert)');
ob_start(); admin_rz_view(); $html = ob_get_clean();
t(str_contains($html, 'Vorschau (nicht gespeichert)') && str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>alert') && str_contains($html, 'id="rz-18-darkroom"') && str_contains($html, 'Vorlagen &amp; Aufträge'),
  'Zentrale (Besitzerin): Vorschau escaped, Karte je 18+-Satz, Vorlagen eingeklappt');
$_GET = ['ansicht' => 'editor', 'dienst' => 'ghost18', 'bereich' => '18'];
ob_start(); admin_rz_view(); $html2 = ob_get_clean(); $_GET = [];
t(str_contains($html2, 'rz18-a18_alter') === false && str_contains($html2, 'rz18-ghost18_hinweis') && str_contains($html2, '［Platzhalter ghost18_hinweis'), 'Regel-Editor 18+: Felder je fester Schlüssel, sichtbare Platzhalter');
t(str_contains($html, 'class="panel sz-xl"') && str_contains($html, 'sz-m') && str_contains($html, 'class="grid2') && str_contains($html, RZ_18_SCHUTZ), 'Karte im 4er-Raster (sz-*), Schutzsatz sichtbar');
$msg = admin_rz_post('rz18_save', []);
$tx = rz18_texts();
t(str_contains($msg, 'Gespeichert') && str_contains($tx['strip_inhalte'], $MARK) && str_contains($tx['chat18_verhalten'], $MARK) && !isset($_SESSION['rz18_draft']) && $nsfwLog('Regeln 18+: Texte gespeichert') >= 1
  && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE detail LIKE " . $db->quote('%' . $MARK . '%'))->fetchColumn() === 0, 'Speichern: je Satz neue Fassung, 18+-Protokoll, kein 18+-Text im allgemeinen Audit');
t(throws(fn() => admin_rz_post('rz18_save', [])), 'Entwurf gilt nur einmal');
admin_rz_post('rz18_form', ['t' => ['bot18_bereich' => 'Bot-Regel ' . $MARK, 'gibtsnicht' => 'x']]);
t(str_contains(rz18_texts()['bot18_bereich'], $MARK), 'Felder: unbekannte Schlüssel werden ignoriert, bekannte gespeichert');
admin_rz_post('rz18_form', ['t' => ['a18_rechtliches' => 'Hausrecht ' . $MARK, 'a18_respekt' => 'Respekt ' . $MARK]]);
$w18 = json_encode(rz_compose('webseite18'), JSON_UNESCAPED_UNICODE);
t(str_contains($w18, 'Hausrecht ' . $MARK) && str_contains($w18, 'Respekt ' . $MARK) && !str_contains(json_encode(rz_compose('darkroom'), JSON_UNESCAPED_UNICODE), 'Hausrecht ' . $MARK)
  && str_contains(json_encode(rz_compose('darkroom'), JSON_UNESCAPED_UNICODE), 'Respekt ' . $MARK) && !str_contains(json_encode(rz_compose('matrix18'), JSON_UNESCAPED_UNICODE), 'Hausrecht ' . $MARK)
  && count(rz_compose('darkroom', true)) <= RZ_PIXELFED_MAX_RULES - 3, 'Rahmen-Abschnitte nur auf der Webseite; GhostStrip bleibt unter der Pixelfed-Grenze (auch mit allen Platzhaltern)');

// ---------- Zusammensetzen + Trennung
$ex = [];
foreach (array_keys(RZ_ZIELE) as $z) $ex[$z] = json_encode(rz_compose($z), JSON_UNESCAPED_UNICODE);
$leak = false; foreach (['webseite', 'mastodon', 'pixelfed', 'matrix', 'discord'] as $z) if (str_contains($ex[$z], $MARK) || str_contains($ex[$z], RZ_18_SCHUTZ) || str_contains($ex[$z], 'Einverständnis zuerst')) $leak = true;
t(!$leak, '🔞 nie in jugendfreien Zielen (Webseite, GhostSocials, GhostPictures, GhostChat, GhostBot)');
t(str_contains($ex['darkroom'], $MARK) && str_contains($ex['matrix18'], $MARK) && str_contains($ex['discord18'], $MARK) && !str_contains($ex['matrix18'], 'Kink ' . $MARK) && !str_contains($ex['darkroom'], 'Bot-Regel'),
  '18+-Ziele bekommen ihre Abschnitte (18++ nur im eigenen Ziel)');
$dr = rz_compose('darkroom');
t(end($dr)['text'] === RZ_18_SCHUTZ && end($dr)['quelle'] === 'code' && !str_contains($ex['darkroom'], 'Platzhalter'), 'Schutzsatz per Code am Ende, Platzhalter nie im Export');
$exports = [];
foreach (array_keys(RZ_AGENT_ARGS) as $z) $exports[$z] = rz_export($z);
t($exports['mastodon']['r18'] === false && $exports['darkroom']['r18'] === true && $exports['matrix18']['r18'] === true && !str_contains(json_encode($exports['mastodon'], JSON_UNESCAPED_UNICODE), $MARK)
  && !str_contains(json_encode($exports['pixelfed'], JSON_UNESCAPED_UNICODE), $MARK) && !str_contains(json_encode($exports['matrix'], JSON_UNESCAPED_UNICODE), $MARK), 'Export: 18+-Kennzeichen je Ziel, kein 18+-Text in SFW-Exporten');
t(throws(fn() => rz_export('webseite')) && throws(fn() => rz_export('discord18')), 'Export nur für verteilbare Ziele');
// Grenzen
$m = $exports['mastodon']['rules'];
$okLen = true; foreach ($m as $r) if (mb_strlen($r['text']) > 300) $okLen = false;
$long = array_values(array_filter($m, fn($r) => str_starts_with($r['text'], 'Lang:')))[0] ?? null;
t($okLen && $long && str_ends_with($long['text'], '…') && str_starts_with($long['hint'], '…') && str_ends_with($long['hint'], 'Extra') && $exports['mastodon']['ok'], 'GhostSocials: höchstens 300 Zeichen, Rest + Hinweis im Hinweis');
t(rz_has_error(rz_limits('pixelfed', array_fill(0, 30, ['icon' => '', 'titel' => '', 'text' => 'Regel Nummer', 'hint' => ''])))
  && rz_has_error(rz_limits('pixelfed', [['icon' => '', 'titel' => '', 'text' => 'kurz', 'hint' => '']]))
  && rz_has_error(rz_limits('darkroom', array_fill(0, 28, ['icon' => '', 'titel' => '', 'text' => 'Regel Nummer', 'hint' => ''])))
  && !rz_has_error(rz_limits('pixelfed', array_fill(0, 29, ['icon' => '', 'titel' => '', 'text' => 'Regel Nummer', 'hint' => '']))), 'GhostPictures/GhostStrip: höchstens 29/27 Regeln (Platz für Server-Hinweise), 5–1000 Zeichen');
t(rz_split300(str_repeat('a', 300)) === [str_repeat('a', 300), ''] && mb_strlen(rz_split300(str_repeat('ab ', 200))[0]) <= 300, 'Mastodon-Teilung an der Wortgrenze');
$pl = rz_payload('matrix', [['icon' => '🤝', 'titel' => 'A<b>', 'text' => 'x & y', 'hint' => '']]);
t(str_contains($pl['html'], 'A&lt;b&gt;') && str_contains($pl['html'], 'x &amp; y') && str_contains($pl['text'], 'A<b>: x & y'), 'GhostChat: HTML escaped, Text roh');

// ---------- GhostBot (siteapi rules.get)
$b1 = botapi_service('rules.get', [], time());
$b2 = botapi_service('rules.get', ['bereich' => '18'], time());
$b3 = botapi_service('rules.get', ['bereich' => '18', 'adult_ok' => 'true'], time());
$b4 = botapi_service('rules.get', ['bereich' => '18', 'adult_ok' => true], time());
set_setting('discord_nsfw_off', '1'); $b5 = botapi_service('rules.get', ['bereich' => '18', 'adult_ok' => true], time()); set_setting('discord_nsfw_off', '');
t($b1['ok'] && $b1['bereich'] === 'sfw' && !str_contains(json_encode($b1, JSON_UNESCAPED_UNICODE), $MARK) && count($b1['rules']) >= 2, 'Bot: jugendfrei ohne 18+-Text');
t(!$b2['ok'] && !$b3['ok'] && $b2['rules'] === [] && $b3['rules'] === [] && !$b5['ok'] && !str_contains(json_encode([$b2, $b3, $b5], JSON_UNESCAPED_UNICODE), $MARK), 'Bot: 18+ nie ohne adult_ok === true, nie bei Not-Aus');
t($b4['ok'] && str_contains(json_encode($b4, JSON_UNESCAPED_UNICODE), 'Bot-Regel ' . $MARK) && end($b4['rules'])['text'] === RZ_18_SCHUTZ, 'Bot: 18+ mit adult_ok (Kanal mit Altersgrenze) + Schutzsatz');
t(in_array('rules.get', BOTAPI_SERVICE, true), 'siteapi-Dienst „rules.get“ registriert');

// ---------- Verteilen (Auftrag „regeln“: nur der Zielname)
t(sv_action_known('regeln') && sv_arg_ok('regeln', 'mastodon') && sv_arg_ok('regeln', 'matrix 18') && !sv_arg_ok('regeln', 'mastodon;id') && !sv_arg_ok('regeln', '') && !sv_arg_ok('regeln', 'discord')
  && !sv_superuser_only('regeln', 'mastodon'), 'server_tab: Auftrag bekannt, nur feste Zielnamen');
$clear(); $login($ED);
t(throws(fn() => admin_rz_post('rz_dist', ['ziel' => 'mastodon']), '/System|RootAdmin/') && !$reqs(), 'Regel-Team ohne Server-Rechte: Verteilen abgelehnt');
t(throws(fn() => admin_rz_post('rz_dist', ['ziel' => 'webseite'])) && throws(fn() => admin_rz_post('rz_dist', ['ziel' => 'darkroom']), '/nur die Besitzerin/') && !$reqs(), 'Webseite nicht verteilbar; 🔞 durch andere → abgelehnt');
$login($OWN);
t(throws(fn() => admin_rz_post('rz_dist', ['ziel' => 'darkroom']), '/ohne zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'Besitzerin: 🔞 verteilen nur mit Passwort + 2FA');
$stepup();
admin_rz_post('rz_dist', ['ziel' => 'mastodon']);
admin_rz_post('rz_dist', ['ziel' => 'darkroom']);
admin_rz_post('rz_dist', ['ziel' => 'matrix18']);
$r = $reqs(); $raw = '';
foreach (glob(SV_DIR . '/requests/*.json') as $f) $raw .= file_get_contents($f);
$args = array_map(fn($x) => $x['action'] . ':' . $x['arg'], $r); sort($args);
t($args === ['regeln:darkroom', 'regeln:mastodon', 'regeln:matrix 18'] && !str_contains($raw, $MARK) && !str_contains($raw, 'Respekt'), 'Aufträge enthalten nur den Zielnamen – nie Regeltext');
t(rz_dist_state('mastodon')['state'] === 'angefragt', 'Stand „angefragt“');
t(throws(fn() => sv_request('regeln', 'darkroom', '', user_load($OWN)), '/Besitzerin/'), '🔞-Auftrag nie aus der Admin-App');
t(throws(fn() => fg_request(user_load($EDSYS), 'regeln', 'darkroom'), '/nur die Besitzerin/') && throws(fn() => fg_request(user_load($EDSYS), 'regeln', 'matrix 18'), '/nur die Besitzerin/'), '🔞-Auftrag nie über eine Freigabe (Admin mit System)');
$clear();
// Rückmeldung + Stand
$e = rz_export('mastodon');
rz_dist_report('mastodon', $e['hash'], 'ok');
t(rz_dist_state('mastodon')['state'] === 'aktuell', 'Rückmeldung ok → aktuell');
$login($ED); admin_rz_post('rz_save', ['dienst' => 'mastodon', 'r_text' => ['Neue Mastodon-Regel.']]);
t(rz_dist_state('mastodon')['state'] === 'veraltet' && rz_dist_state('pixelfed')['state'] === 'nie', 'nach Änderung → veraltet; nie verteilt → offen');
rz_dist_report('pixelfed', str_repeat('a', 64), 'fehler', 'GNRZ=fehler:laenge');
t(rz_dist_state('pixelfed')['state'] === 'fehler' && str_contains(rz_dist_state('pixelfed')['text'], 'laenge'), 'Rückmeldung Fehler → sichtbar');
t(throws(fn() => rz_dist_report('webseite', str_repeat('a', 64), 'ok')) && throws(fn() => rz_dist_report('mastodon', 'xyz', 'ok')) && throws(fn() => rz_dist_report('mastodon', str_repeat('a', 64), 'gut')), 'Rückmeldung streng geprüft');
ob_start(); admin_rz_view(); $html = ob_get_clean();
t(!str_contains($html, $MARK) && !str_contains($html, 'rz18_check') && str_contains($html, 'nur die Besitzerin') && !str_contains($html, 'GhostStrip (Darkroom)'), 'Zentrale (Regel-Team): kein 18+-Text, keine 18+-Felder/Ziele');

// ---------- Agent (gleiche Liste) + Root-Werkzeug
$agent = (string)file_get_contents($root . '/server/libexec/ghostnode-agent.py');
preg_match('/# >>> gn-regeln-agent\n(.*?)# <<< gn-regeln-agent/s', $agent, $mm);
$py = "import json, sys\nROOT_SCRIPT='R'\n" . ($mm[1] ?? '') . "\nprint(json.dumps({a: rz_action(a)[0] for a in sys.argv[1:]}))\n";
file_put_contents($tmp . '/agent.py', $py);
$o = json_decode((string)shell_exec('python3 -I ' . escapeshellarg($tmp . '/agent.py') . ' mastodon "matrix 18" "mastodon;id" darkroom'), true);
t(($o['mastodon'] ?? null) === ['bash', 'R', 'mastodon', 'regeln'] && ($o['matrix 18'] ?? null) === ['bash', 'R', 'matrix', 'regeln', '18'] && ($o['mastodon;id'][0] ?? '') === 'sh'
  && ($o['darkroom'] ?? null) === ['bash', 'R', 'darkroom', 'regeln'] && array_keys(RZ_AGENT_ARGS) === ['mastodon', 'pixelfed', 'darkroom', 'matrix', 'matrix18'], 'Agent: feste Befehlsform je Ziel, Unbekanntes → Fehler');
t(str_contains($agent, "if act == 'regeln' and arg not in ('mastodon', 'pixelfed', 'matrix sfw'): return False,"), 'Agent: 🔞-Ziele nur RootAdmin/Besitzerin (nie Server-Code/Freigabe)');
// tools/regeln.php (als Kommandozeile, gleiche Datenbank)
$wrap = $tmp . '/wrap.php';
file_put_contents($wrap, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = ' . var_export($GLOBALS['__db_cfg'] ?? null, true) . '; if ($c) $GLOBALS["__db_cfg"] = $c;'
    . ' $argv = array_merge([' . var_export($root . '/tools/regeln.php', true) . '], array_slice($argv, 1)); $_SERVER["argv"] = $argv; require ' . var_export($root . '/tools/regeln.php', true) . ';');
$cli = function (array $a, string $stdin = '') use ($wrap) {
    $p = proc_open(array_merge([PHP_BINARY, $wrap], $a), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
    fwrite($pp[0], $stdin); fclose($pp[0]); $out = stream_get_contents($pp[1]); $err = stream_get_contents($pp[2]); $rc = proc_close($p);
    return [$rc, $out, $err];
};
[$rc, $out] = $cli(['export', 'pixelfed']);
$j = json_decode($out, true);
t($rc === 0 && ($j['ziel'] ?? '') === 'pixelfed' && ($j['r18'] ?? null) === false && is_array($j['rules'] ?? null) && !str_contains($out, $MARK), 'tools/regeln.php export pixelfed (ohne 18+)');
[$rc, $out] = $cli(['export', 'darkroom']);
t($rc === 0 && str_contains($out, $MARK) && (json_decode($out, true)['r18'] ?? null) === true, 'tools/regeln.php export darkroom (nur 18+-Ziel)');
[$rc] = $cli(['export', 'webseite']); [$rc2] = $cli(['export']);
t($rc === 1 && $rc2 === 2, 'tools/regeln.php: fremdes Ziel / fehlende Angabe → Fehler');
[$rc] = $cli(['gemeldet', 'pixelfed', (string)$j['hash'], 'ok'], 'übernommen');
t($rc === 0 && rz_dist_state('pixelfed')['state'] === 'aktuell', 'tools/regeln.php gemeldet → Stand aktuell');

// ---------- Seiten
$page = function (string $file, ?int $uid) use ($tmp, $root) {
    $w = $tmp . '/page.php';
    file_put_contents($w, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = ' . var_export($GLOBALS['__db_cfg'] ?? null, true) . '; if ($c) $GLOBALS["__db_cfg"] = $c;'
        . ' $_SERVER["REMOTE_ADDR"] = "127.0.0.1"; $_SERVER["SCRIPT_NAME"] = "/' . $file . '"; $_SERVER["REQUEST_METHOD"] = "GET"; chdir(' . var_export($root, true) . '); require ' . var_export($root . '/' . $file, true) . ';');
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($w) . ' 2>&1');
};
$h = $page('regeln.php', null);
t(preg_match('/<h1[^>]*>(?:<[^<>]*>|\s)*Regeln/', $h) === 1 && str_contains($h, 'Sei nett &lt;b&gt;zu&lt;/b&gt; allen.') && str_contains($h, 'Neue Mastodon-Regel.') && str_contains($h, 'nx-masonry') && preg_match('/rg-card sz-m/', $h)
  && !str_contains($h, $MARK) && !str_contains($h, RZ_18_SCHUTZ) && !str_contains($h, 'Einverständnis zuerst'), 'regeln.php: jugendfrei aus der Datenbank, escaped, 4er-Raster, nie 18+');
$h18 = $page('regeln18.php', null);
t(!str_contains($h18, $MARK) && !str_contains($h18, 'Einverständnis zuerst'), 'regeln18.php ohne Anmeldung: kein 18+-Text (Tor unverändert)');
$src18 = (string)file_get_contents($root . '/regeln18.php');
t(str_contains($src18, "if (!botsso_verified18(\$me)) render_notice_page(403") && str_contains($src18, "if (!\$me) { header('Location: admin.php?next=regeln18.php'); exit; }") && str_contains($src18, "if (adult_pp_allowed(\$me))"),
  'regeln18.php: Tor (Anmeldung + Verified 18+) unverändert, 18++ nur mit eigener Rolle (fail closed)');
t(in_array('regeln18.php', PAGE_IGNORE, true), 'regeln18.php nie im öffentlichen Menü');

// ---------- Grok-Auftrag (im Code, rz18_prompt): alle Schlüssel, harte Grenzen, DE + EN – die frühere docs/-Vorlage liegt jetzt privat
$gp = rz18_prompt();
$allKeys = true; foreach (array_keys(RZ_18_KEYS) as $k) if (substr_count($gp, '"' . $k . '"') < 2 || !isset(RZ_18_HINTS[$k])) $allKeys = false;
$tplJ = json_decode(substr($gp, (int)strrpos($gp, "\n{")), true);
t($allKeys && count(RZ_18_HINTS) === count(RZ_18_KEYS) && str_contains($gp, 'Minderjährig') && str_contains($gp, 'minors') && str_contains($gp, 'Einvernehmen') && str_contains($gp, 'consent')
  && str_contains($gp, 'Deutsch') && str_contains($gp, 'English') && is_array($tplJ) && array_keys($tplJ) === array_keys(RZ_18_KEYS) && !str_contains($gp, 'GhostSex') && !str_contains($gp, RZ_18_SCHUTZ),
  'rz18_prompt(): alle Schlüssel (DE + EN), harte Grenzen, JSON-Vorlage = RZ_18_KEYS, Schutzsatz nicht im Auftrag');
t(!is_file($root . '/docs/regeln18-grok-prompt.md') && !str_contains((string)file_get_contents($root . '/inc/admin/regeln_tab.php'), 'docs/regeln18-grok-prompt.md'), 'keine Verweise auf die entfernte öffentliche Vorlage');
// ---------- siteapi rules.get mit Parameter dienst (#117)
$d0 = botapi_service('rules.get', [], time());
$d1 = botapi_service('rules.get', ['dienst' => 'mastodon'], time());
$d2 = botapi_service('rules.get', ['dienst' => 'nix'], time());
$d3 = botapi_service('rules.get', ['dienst' => 'darkroom', 'adult_ok' => true], time());
$d4 = botapi_service('rules.get', ['dienst' => 'ghost18', 'adult_ok' => true, 'bereich' => '18'], time());
$d5 = botapi_service('rules.get', ['dienst' => 'discord', 'bereich' => '18', 'adult_ok' => true], time());
t($d0['ok'] && !isset($d0['dienst']) && $d0['bereich'] === 'sfw' && !isset($d0['url']), 'rules.get ohne dienst: unveraendert');
t($d1['ok'] && $d1['dienst'] === 'mastodon' && str_ends_with($d1['url'], '/regeln.php#mastodon') && $d1['rules'] !== [], 'rules.get dienst=mastodon: Regeln + dienst + url');
t(!$d2['ok'] && $d2['error'] === 'dienst_unbekannt' && $d2['rules'] === [], 'rules.get unbekannter dienst -> dienst_unbekannt');
t(!$d3['ok'] && $d3['error'] === 'dienst_unbekannt' && $d3['rules'] === [] && !$d4['ok'] && $d4['rules'] === [] && !$d5['ok'] && $d5['rules'] === [], '18+-Dienst / bereich=18 ueber dienst abgelehnt, auch mit adult_ok');
set_setting('discord_nsfw_off', '1'); $d6 = botapi_service('rules.get', ['dienst' => 'mastodon'], time()); set_setting('discord_nsfw_off', '');
t($d6['ok'] && $d6['rules'] === $d1['rules'], 'Not-Aus aendert den jugendfreien dienst-Satz nicht');
t(str_contains((string)file_get_contents($root . '/regeln.php'), 'id="allgemein"') && str_contains((string)file_get_contents($root . '/regeln.php'), 'id="<?php echo e($d); ?>"'), 'regeln.php: Anker je Dienst');

// ---------- 🌐 Übersetzungen (Migration 25, de = Quelle, en/fr/ja)
t(SITE_SCHEMA_VERSION >= 25 && (int)$db->query('SELECT COUNT(*) FROM rules_tr')->fetchColumn() === 0, 'Migration 25: rules_tr (' . $engine . ')');
t(RZ_TR_SPRACHEN === ['en', 'fr', 'ja'] && array_keys(RZ_SPRACHEN) === ['de', 'en', 'fr', 'ja'] && str_contains((string)file_get_contents($root . '/assets/js/site-i18n.js'), "const LANGS = { de: ['Deutsch', 'de-DE', 'DE'], en: ['English', 'en-GB', 'EN'], fr: ['Français', 'fr-FR', 'FR'], ja: ['日本語', 'ja-JP', 'JP'] }"),
  'Sprachen = Sprachmenü der Seite (site-i18n.js)');
t(count(RZ_18_TITEL_TR) === count(RZ_18_KEYS) && !array_diff_key(RZ_18_KEYS, RZ_18_TITEL_TR) && count(RZ_18_SCHUTZ_TR) === 3 && count(RZ_18_SCHUTZ_TITEL_TR) === 3, '18+-Überschriften + Schutzsatz: Übersetzung je Schlüssel im Code');
$login($ED);
$al = rz_set('allgemein', 'sfw')['items'];
t(array_column($al, 'key') === ['r1', 'r2'] && array_column(rz_set('webseite', 'sfw')['items'], 'key') === [], 'jugendfrei: stabile Kennungen r1, r2 …');
// Prüfung
$J = fn($a) => json_encode($a, JSON_UNESCAPED_UNICODE);
$EN1 = ['titel' => 'Respect', 'text' => 'Be nice <b>to</b> everyone.', 'hinweis' => ''];
t(throws(fn() => admin_rz_post('rztr_check', ['lang' => 'es', 'json' => $J(['allgemein.r1' => $EN1])]), '/Unbekannte Sprache/') && throws(fn() => admin_rz_post('rztr_check', ['lang' => '', 'json' => $J(['allgemein.r1' => $EN1])]), '/Unbekannte Sprache/')
  && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['es' => ['allgemein.r1' => $EN1]])]), '/Unbekannte Sprache „es“/')
  && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'de', 'json' => $J(['allgemein.r1' => $EN1])]), '/Deutsch ist die Quelle/')
  && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['de' => ['allgemein.r1' => $EN1]])]), '/Deutsch ist die Quelle/'), 'Übersetzung: unbekannte Sprache / Deutsch → abgelehnt');
t(throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['allgemein.r9' => $EN1])]), '/Unbekannte Schlüssel/') && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['allgemein.r1' => ['text' => 'x']])]), '/titel fehlt/')
  && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['allgemein.r1' => $EN1 + ['boese' => 'x']])]), '/unbekanntes Feld/') && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['allgemein.r1' => 'nur Text'])]), '/Objekt/')
  && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['allgemein.r1' => ['titel' => 'R', 'text' => str_repeat('y', RZ_MAX_TEXT + 1)]])]), '/zu lang/') && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => str_repeat(' ', RZ_MAX_JSON_TR + 1)]), '/zu groß/')
  && throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['a18_alter' => 'x'])]), '/Unbekannte Schlüssel/'), 'Übersetzung: unbekannte Schlüssel (auch 18+-Schlüssel im SFW-Import), fehlender Titel, fremdes Feld, zu lang → abgelehnt');
$login($NO);
t(throws(fn() => admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['allgemein.r1' => $EN1])]), '/rules\.manage/'), 'Übersetzung ohne rules.manage → abgelehnt');
$login($ED);
$msg = admin_rz_post('rztr_check', ['lang' => 'en', 'json' => "```json\n" . $J(['allgemein.r1' => $EN1, 'allgemein.r2' => ['titel' => 'No hate', 'text' => 'No hate.', 'hinweis' => '']]) . "\n```"]);
t(str_contains($msg, 'en 2') && (int)$db->query('SELECT COUNT(*) FROM rules_tr')->fetchColumn() === 0, 'Prüfen → Vorschau, noch nicht gespeichert');
ob_start(); admin_rz_view(); $html = ob_get_clean();
t(str_contains($html, 'Übersetzung – Vorschau') && str_contains($html, 'Be nice &lt;b&gt;to&lt;/b&gt;') && str_contains($html, 'rztr_check') && !str_contains($html, 'rz18tr_check') && str_contains($html, 'Übersetzungs-Auftrag'), 'Zentrale: Übersetzungs-Vorschau escaped, Regel-Team ohne 18+-Übersetzung');
$msg = admin_rz_post('rztr_save', []);
t(str_contains($msg, '2 gespeichert') && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'Regeln: Übersetzung gespeichert'")->fetchColumn() === 1, 'Speichern + Audit');
// mehrsprachig in einem Rutsch
admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['fr' => ['allgemein.r1' => ['titel' => 'Respect', 'text' => 'Sois gentil.', 'hinweis' => '']], 'ja' => ['allgemein.r1' => ['titel' => '敬意', 'text' => 'みんなに親切に。', 'hinweis' => '']]])]);
admin_rz_post('rztr_save', []);
$w = ['de' => rz_compose_lang('webseite', 'de'), 'en' => rz_compose_lang('webseite', 'en'), 'fr' => rz_compose_lang('webseite', 'fr'), 'ja' => rz_compose_lang('webseite', 'ja')];
t($w['en'][0]['text'] === 'Be nice <b>to</b> everyone.' && $w['en'][0]['tr'] === 'ok' && $w['fr'][0]['text'] === 'Sois gentil.' && $w['ja'][0]['titel'] === '敬意' && $w['de'][0]['text'] === 'Sei nett <b>zu</b> allen.', 'Sprachwahl: en/fr/ja aus einem mehrsprachigen JSON');
t($w['fr'][1]['tr'] === 'fehlt' && $w['fr'][1]['lang'] === 'de' && $w['fr'][1]['text'] === 'Kein Hass.' && count($w['fr']) === count($w['de']), 'Fallback: fehlende Übersetzung → deutscher Text, nie leer');
// veraltet + Kennungen über Fassungen
$inX = ['dienst' => 'allgemein', 'r_icon' => ['✨', '🤝', '🚫'], 'r_titel' => ['Neu', 'Respekt', 'Kein Hass'], 'r_text' => ['Ganz neue Regel.', 'Sei nett <b>zu</b> allen!', 'Kein Hass.'], 'r_hint' => ['', '', '']];
admin_rz_post('rz_save', $inX);
$al = rz_set('allgemein', 'sfw')['items'];
$en = rz_compose_lang('webseite', 'en');
t(array_column($al, 'key') === ['r3', 'r1', 'r2'] && $en[0]['tr'] === 'fehlt' && $en[1]['tr'] === 'veraltet' && $en[1]['text'] === 'Be nice <b>to</b> everyone.' && $en[2]['tr'] === 'ok' && $en[2]['text'] === 'No hate.',
  'neue Fassung: neue Regel bekommt neue Kennung, unveränderte behält ihre Übersetzung, geänderter Text → „veraltet“ (weiter gezeigt)');
$vX = rz_set('allgemein', 'sfw')['version'];
admin_rz_post('rz_restore', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'version' => $vX - 1]);
$en = rz_compose_lang('webseite', 'en');
t(array_column(rz_set('allgemein', 'sfw')['items'], 'key') === ['r1', 'r2'] && $en[0]['tr'] === 'ok' && $en[1]['tr'] === 'ok', 'Zurückholen: alter deutscher Text → Übersetzung wieder aktuell');
admin_rz_post('rz_save', $inX);
t(rz_tr_stand(false)['en']['veraltet'] === 1 && rz_tr_stand(false)['en']['ok'] === 1, 'Stand je Sprache: aktuell / veraltet / fehlt');
// Löschen per leerem Objekt
admin_rz_post('rztr_check', ['lang' => 'ja', 'json' => $J(['allgemein.r1' => ['titel' => '', 'text' => '', 'hinweis' => '']])]);
t(str_contains(admin_rz_post('rztr_save', []), '1 entfernt') && rz_compose_lang('webseite', 'ja')[1]['tr'] === 'fehlt', 'leere Übersetzung → entfernt (wieder Deutsch)');
// GhostSocials: nur aktuelle Übersetzungen, höchstens 300 Zeichen
$mk = rz_set('mastodon', 'sfw')['items'][0]['key'];
admin_rz_post('rztr_check', ['lang' => 'en', 'json' => $J(['mastodon.' . $mk => ['titel' => '', 'text' => str_repeat('Word ', 90) . 'End.', 'hinweis' => '']])]);
admin_rz_post('rztr_save', []);
$e = rz_export('mastodon');
$tr0 = $e['rules'][count(rz_set('allgemein', 'sfw')['items'])]['translations'] ?? [];
$hasStale = false; foreach ($e['rules'] as $r) if (str_contains(json_encode($r['translations'] ?? [], JSON_UNESCAPED_UNICODE), 'Be nice')) $hasStale = true;
t($e['ok'] && isset($tr0['en']) && mb_strlen($tr0['en']['text']) <= 300 && str_starts_with($tr0['en']['hint'], '…') && !$hasStale && !isset($e['rules'][0]['translations']), 'GhostSocials-Export: aktuelle Übersetzungen (≤ 300, Rest im Hinweis), veraltete/fehlende nicht');
$hm = rz_hash('mastodon'); rz_tr_store(['fr' => ['mastodon.' . $mk => ['titel' => '', 'text' => 'Règle', 'hinweis' => '']]], false, current_user());
t($hm !== rz_hash('mastodon'), 'Prüfsumme GhostSocials enthält die Übersetzungen (neue Übersetzung → „veraltet“)');
$pp = rz_export('pixelfed'); $mx = rz_export('matrix');
t(!str_contains(json_encode([$pp, $mx], JSON_UNESCAPED_UNICODE), 'Word Word') && !str_contains(json_encode([$pp, $mx], JSON_UNESCAPED_UNICODE), 'No hate'), 'GhostPictures/GhostChat bleiben deutsch');
// GhostBot lang
$bl = botapi_service('rules.get', ['lang' => 'en'], time());
$bg = botapi_service('rules.get', ['lang' => 'en-GB', 'dienst' => 'allgemein'], time());
$bs = botapi_service('rules.get', ['lang' => 'es'], time());
$bx = botapi_service('rules.get', ['lang' => '<x>'], time());
t($bl['ok'] && $bl['lang'] === 'en' && str_contains($J($bl), 'No hate.') && $bg['ok'] && $bg['lang'] === 'en' && str_contains($J($bg), 'No hate.') && $bs['ok'] && $bs['lang'] === 'de' && !str_contains($J($bs), 'No hate.')
  && !$bx['ok'] && $bx['error'] === 'sprache_unbekannt' && $bx['rules'] === [], 'GhostBot rules.get lang: en, en-GB → en, andere Sprache → de, Unsinn → Fehler');

// ---------- 🔞 Übersetzungen: nur Besitzerin + Passwort/2FA, nie bei Not-Aus, nie in jugendfreie Ziele
$M2 = 'TR18-' . bin2hex(random_bytes(4));
$j18 = $J(['en' => ['strip_inhalte' => 'Own pictures only. ' . $M2, 'bot18_bereich' => 'Bot rule ' . $M2, 'a18_rechtliches' => 'House rules ' . $M2], 'fr' => ['strip_inhalte' => 'Photos perso. ' . $M2], 'ja' => ['strip_inhalte' => '自分の写真のみ。' . $M2]]);
$b18 = $nsfwLog('Regeln 18+: Übersetzung Vorschau abgelehnt');
$login($EDSYS); $stepup();
t(throws(fn() => admin_rz_post('rz18tr_check', ['lang' => 'en', 'json' => $j18]), '/nur die Besitzerin/') && !isset($_SESSION['rz18tr_draft']) && $nsfwLog('Regeln 18+: Übersetzung Vorschau abgelehnt') === $b18 + 1
  && throws(fn() => admin_rz_post('rz18tr_save', []), '/nur die Besitzerin/'), '18+-Übersetzung: Regel-Team (auch mit System) abgelehnt + 18+-Protokoll');
$login($OWN);
t(throws(fn() => admin_rz_post('rz18tr_check', ['lang' => 'en', 'json' => $j18]), '/neu anmelden|Zwei-Faktor/'), '18+-Übersetzung: Besitzerin ohne 2FA-Anmeldung → abgelehnt');
$stepup();
set_setting('discord_nsfw_off', '1');
t(throws(fn() => admin_rz_post('rz18tr_check', ['lang' => 'en', 'json' => $j18]), '/Not-Aus/'), '18+-Übersetzung: Not-Aus → gesperrt');
set_setting('discord_nsfw_off', '');
t(throws(fn() => admin_rz_post('rz18tr_check', ['lang' => 'en', 'json' => $J(['schutz' => 'weg'])]), '/Unbekannte Schlüssel/') && throws(fn() => admin_rz_post('rz18tr_check', ['lang' => 'en', 'json' => $J(['allgemein.r1' => 'x'])]), '/Unbekannte Schlüssel/')
  && throws(fn() => admin_rz_post('rz18tr_check', ['lang' => 'xx', 'json' => $J(['strip_inhalte' => 'x'])]), '/Unbekannte Sprache/') && throws(fn() => admin_rz_post('rz18tr_check', ['lang' => 'en', 'json' => $J(['ko' => ['strip_inhalte' => 'x']])]), '/Unbekannte Sprache/')
  && throws(fn() => admin_rz_post('rz18tr_check', ['lang' => 'en', 'json' => $J(['strip_inhalte' => ['x']])]), '/nur Text/'), '18+-Übersetzung: Schutzsatz/SFW-Schlüssel/unbekannte Sprache/kein Text → abgelehnt');
$msg = admin_rz_post('rz18tr_check', ['lang' => 'en', 'json' => $j18]);
ob_start(); admin_rz_view(); $html = ob_get_clean();
t(str_contains($msg, 'en 3') && str_contains($msg, 'fr 1') && str_contains($html, '18+-Übersetzung – Vorschau') && str_contains($html, 'rz18tr_check') && str_contains($html, RZ_18_SCHUTZ_TR['en']), '18+-Übersetzung: mehrsprachiges JSON → Vorschau (Schutzsatz per Code)');
$msg = admin_rz_post('rz18tr_save', []);
t(str_contains($msg, 'gespeichert') && $nsfwLog('Regeln 18+: Übersetzung gespeichert') >= 1 && (int)$db->query('SELECT COUNT(*) FROM audit_log WHERE detail LIKE ' . $db->quote('%' . $M2 . '%') . ' OR action LIKE ' . $db->quote('%Übersetzung%18%'))->fetchColumn() === 0,
  '18+-Übersetzung gespeichert: 18+-Protokoll, nichts im allgemeinen Audit');
$s18 = rz18_items_lang('darkroom', '18', 'en');
$w18en = rz_compose_lang('webseite18', 'en');
t(str_contains($s18[0]['text'], $M2) && $s18[0]['titel'] === RZ_18_TITEL_TR['strip_inhalte'][0] && end($w18en)['text'] === RZ_18_SCHUTZ_TR['en'] && end($w18en)['titel'] === RZ_18_SCHUTZ_TITEL_TR['en']
  && rz_compose_lang('webseite18', 'de') === array_map(fn($it) => $it + ['lang' => 'de', 'tr' => 'de'], rz_compose('webseite18')), '18+ in en: Text + Überschrift übersetzt, Schutzsatz per Code übersetzt; de unverändert');
$leak = false;
foreach (['webseite', 'mastodon', 'pixelfed', 'matrix', 'discord'] as $z) foreach (['de', 'en', 'fr', 'ja'] as $l) { $x = $J(rz_compose_lang($z, $l)); if (str_contains($x, $M2) || str_contains($x, RZ_18_SCHUTZ_TR['en']) || str_contains($x, $MARK)) $leak = true; }
foreach (['mastodon', 'pixelfed', 'matrix'] as $z) if (str_contains($J(rz_export($z)), $M2)) $leak = true;
foreach (['en', 'fr', 'ja'] as $l) { if (str_contains($J(botapi_service('rules.get', ['lang' => $l], time())), $M2) || str_contains($J(botapi_service('rules.get', ['lang' => $l, 'dienst' => 'discord'], time())), $M2)) $leak = true;
    if (str_contains(rz_tr_prompt($l), $M2)) $leak = true; }
if (str_contains($J(rz_export('darkroom')), $M2) || str_contains($J(rz_export('matrix18')), $M2)) $leak = true;   // GhostStrip + 🔞-Räume bleiben deutsch
if (str_contains((string)file_get_contents($root . '/assets/js/site-dict.js'), RZ_18_SCHUTZ_TR['en']) || str_contains((string)file_get_contents($root . '/assets/js/site-dict.js'), RZ_18_TITEL_TR['a18_verboten'][0])) $leak = true;
t(!$leak, '🔞-Übersetzungen nie in jugendfreien Zielen/Exporten/Bot/Aufträgen (keine Sprache), nie in site-dict.js; GhostStrip/🔞-Räume bleiben deutsch');
$b18e = botapi_service('rules.get', ['bereich' => '18', 'adult_ok' => true, 'lang' => 'en'], time());
$b18n = botapi_service('rules.get', ['bereich' => '18', 'lang' => 'en'], time());
t($b18e['ok'] && str_contains($J($b18e), 'Bot rule ' . $M2) && end($b18e['rules'])['text'] === RZ_18_SCHUTZ_TR['en'] && !$b18n['ok'] && $b18n['rules'] === [], 'GhostBot 18+ en: nur mit adult_ok, Schutzsatz übersetzt');
set_setting('discord_nsfw_off', '1');
$p1 = rz18_items_lang('darkroom', '18', 'en'); $p2 = rz_compose_lang('webseite18', 'ja'); $p3 = botapi_service('rules.get', ['bereich' => '18', 'adult_ok' => true, 'lang' => 'fr'], time()); $p4 = rz_tr_rows('darkroom', '18', 'en'); $p5 = rz_tr_stand(true);
set_setting('discord_nsfw_off', '');
t($p1 === [] && $p2 === [] && !$p3['ok'] && $p3['rules'] === [] && $p4 === [] && $p5 === [], 'Not-Aus: 18+ in keiner Sprache sichtbar');
// veraltet bei 18+
admin_rz_post('rz18_form', ['t' => ['strip_inhalte' => 'Neuer deutscher Text ' . $MARK]]);
$s18 = rz18_items_lang('darkroom', '18', 'en');
t($s18[0]['tr'] === 'veraltet' && str_contains($s18[0]['text'], $M2) && rz18_items_lang('darkroom', '18', 'fr')[0]['tr'] === 'veraltet', '18+: geänderter deutscher Text → Übersetzung veraltet (weiter gezeigt)');
// Aufträge
$pe = rz18_prompt('en'); $pf = rz_tr_prompt('fr');
t(str_contains($pe, 'minors') && str_contains($pe, 'Minderjährig') && str_contains($pe, 'consent') && str_contains($pe, '"strip_inhalte"') && str_contains($pe, 'English') && !str_contains($pe, RZ_18_SCHUTZ)
  && str_contains($pf, '"allgemein.' . rz_set('allgemein', 'sfw')['items'][0]['key'] . '"') && rz_set('allgemein', 'sfw')['items'][0]['key'] === 'r4' && str_contains($pf, 'Ganz neue Regel.') && str_contains($pf, 'Français') && throws(fn() => rz_tr_prompt('de')) && throws(fn() => rz18_prompt('xx')), 'Aufträge: 18+ EN mit harten Grenzen; SFW FR mit deutschen Texten und festen Schlüsseln (je vergebene Kennung nie wieder: r4)');
// fertige Übersetzungsdatei (optional, Pfad über RZ18_TR_FILE – Inhalt liegt nie im Repo)
if (($f = getenv('RZ18_TR_FILE')) && is_readable($f)) {
    $raw = (string)file_get_contents($f);
    $pj = rz_tr_parse($raw, '', true);
    $msg = admin_rz_post('rz18tr_check', ['lang' => '', 'json' => $raw]);
    $msg2 = admin_rz_post('rz18tr_save', []);
    $c = (int)$db->query("SELECT COUNT(*) FROM rules_tr WHERE bereich = '18'")->fetchColumn();
    t(array_keys($pj) === ['en', 'fr', 'ja'] && count($pj['en']) >= 20 && str_contains($msg, 'Geprüft') && str_contains($msg2, 'gespeichert') && $c >= count($pj['en']) * 3 && rz18_items_lang('allgemein', '18', 'ja')[0]['lang'] === 'ja',
      'fertige Übersetzungsdatei (RZ18_TR_FILE) wird angenommen: ' . implode('/', array_map(fn($l) => $l . ' ' . count($pj[$l]), array_keys($pj))));
} else echo "info Übersetzungsdatei nicht angegeben (RZ18_TR_FILE) – Test übersprungen\n";
// Seiten
$h = $page('regeln.php', null);
t(str_contains($h, 'rz-v rz-v-en') && str_contains($h, 'lang="en"') && str_contains($h, 'No hate.') && str_contains($h, 'Übersetzung veraltet') && str_contains($h, 'Ganz neue Regel.') && str_contains($h, '<html lang="de">')
  && !str_contains($h, $M2) && !str_contains($h, RZ_18_SCHUTZ_TR['en']) && str_contains($h, 'noch nicht übersetzt'), 'regeln.php: alle Sprachen (CSS wählt nach <html lang>), Fallback + veraltet-Hinweis, nie 18+');
t(!str_contains($page('regeln18.php', null), $M2) && str_contains((string)file_get_contents($root . '/regeln18.php'), 'rz18_items_lang($d, $b, $l)'), 'regeln18.php: Übersetzungen nur hinter dem Tor');

// ---------- Regel-JSON + Regel-Editor + Übersicht (Besitzerin 2026-12-19)
$view = function (array $get) { $_GET = $get; ob_start(); try { admin_rz_view(); } finally { $out = ob_get_clean(); $_GET = []; } return $out; };
$noInline = fn(string $h) => !preg_match('/<script(?![^>]*\bsrc=)/i', $h) && !preg_match('/\son(click|change|input|submit)=/i', $h);
$login($ED);
$exp0 = rz_json_text(rz_json_export('allgemein', 'sfw'));
$ej = json_decode($exp0, true);
t(array_keys($ej) === ['dienst', 'bereich', 'de', 'en', 'fr', 'ja'] && isset($ej['de'][0]['id']), 'JSON-Export: alle vier Sprachen und Regelkennungen');
foreach (RZ_TR_SPRACHEN as $lang) t(is_object(json_decode($exp0)->$lang), 'Übersetzungen als Objekt: ' . $lang);
t(throws(fn() => rz_items_from_input(['r_titel' => [1000 => 'Fehlt'], 'r_text' => [1000 => '']]), '/Regel 1: Text fehlt/'), 'Fehler nennt die sichtbare Position');
$checkSfw = ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => $exp0];
admin_rz_post('rzj_check', $checkSfw);
$firstPreview = $_SESSION['rzj_draft']['vorschau'];
admin_rz_post('rzj_check', $checkSfw);
t(throws(fn() => admin_rz_post('rzj_save', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'vorschau' => $firstPreview]), '/Vorschau/') && isset($_SESSION['rzj_draft']), 'Zweiter Tab: alte Vorschau speichert keinen fremden Entwurf');
t(throws(fn() => admin_rz_post('rzj_check', ['json' => '{'] + $checkSfw), '/JSON/') && !isset($_SESSION['rzj_draft']), 'Fehlerhafte Prüfung verwirft die alte Vorschau');
// Roundtrip ohne Änderung: keine neue Fassung, Stand der Übersetzungen unverändert (veraltet bleibt veraltet)
$v0 = rz_set('allgemein', 'sfw')['version']; $st0 = rz_tr_stand(false); $trN0 = (int)$db->query('SELECT COUNT(*) FROM rules_tr')->fetchColumn();
$trU0 = (string)$db->query('SELECT MAX(updated) FROM rules_tr')->fetchColumn();
$m = admin_rz_post('rzj_check', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => $exp0]);
$m2 = admin_rz_post('rzj_save', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'vorschau' => $_SESSION['rzj_draft']['vorschau']]);
t(str_contains($m, 'Geprüft') && str_contains($m2, 'Unverändert') && rz_set('allgemein', 'sfw')['version'] === $v0 && rz_tr_stand(false) === $st0 && (int)$db->query('SELECT COUNT(*) FROM rules_tr')->fetchColumn() === $trN0
  && (string)$db->query('SELECT MAX(updated) FROM rules_tr')->fetchColumn() === $trU0 && !isset($_SESSION['rzj_draft']), 'JSON-Roundtrip: Export → Import ohne Änderung = keine neue Fassung, Übersetzungen unberührt');
// de + en + fr + ja in EINEM JSON, neue Regel ohne Kennung, Reihenfolge
$cur = rz_set('allgemein', 'sfw')['items']; $ids = array_column($cur, 'key');
$maxBefore = rz_sfw_max_id('allgemein', $cur);
$new = ['dienst' => 'allgemein', 'bereich' => 'sfw', 'de' => [
    ['symbol' => '🧪', 'titel' => 'Brandneu', 'text' => 'Eine Regel ohne Kennung <i>Test</i>.'],
    ['id' => $ids[1], 'symbol' => $cur[1]['icon'], 'titel' => $cur[1]['titel'], 'text' => $cur[1]['text'], 'hinweis' => 'Mit Hinweis'],
    ['id' => $ids[0], 'symbol' => $cur[0]['icon'], 'titel' => $cur[0]['titel'], 'text' => $cur[0]['text'] . ' (neu gefasst)', 'hinweis' => ''],
], 'en' => [$ids[1] => ['titel' => 'EN2', 'text' => 'English two.', 'hinweis' => 'EN hint']], 'fr' => [$ids[1] => ['titel' => 'FR2', 'text' => 'Français deux.', 'hinweis' => 'FR indice']],
   'ja' => ['allgemein.' . $ids[1] => ['titel' => 'JA2', 'text' => '日本語。', 'hinweis' => 'JA']]];
$m = admin_rz_post('rzj_check', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => $J($new)]);
t(str_contains($m, 'de: 1 neu, 2 geändert, 1 entfernt, Reihenfolge geändert') && str_contains($m, 'en: 0 neu, 1 geändert') && str_contains($m, 'fr: 0 neu, 1 geändert') && str_contains($m, 'ja: 1 neu') && rz_set('allgemein', 'sfw')['version'] === $v0, 'JSON de+en+fr+ja: Prüfen zeigt die Änderungen, speichert noch nichts');
$html = $view(['ansicht' => 'json', 'dienst' => 'allgemein', 'bereich' => 'sfw']);
t(str_contains($html, 'name="vorschau" value="' . $_SESSION['rzj_draft']['vorschau'] . '"'), 'Formular ist an die geprüfte Vorschau gebunden');
t(str_contains($html, 'Vorschau (nicht gespeichert)') && str_contains($html, 'rzj_save') && str_contains($html, '&lt;i&gt;Test&lt;/i&gt;') && !str_contains($html, '<i>Test</i>') && str_contains($html, 'data-act="rz-copy"') && str_contains($html, 'readonly') && $noInline($html),
  'JSON-Seite: Kopieren-Knopf, readonly-Export, Vorschau escaped, keine Inline-Skripte');
$m = admin_rz_post('rzj_save', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'vorschau' => $_SESSION['rzj_draft']['vorschau']]);
$al = rz_set('allgemein', 'sfw');
t($al['version'] === $v0 + 1 && count($al['items']) === 3 && $al['items'][0]['key'] === 'r' . ($maxBefore + 1) && $al['items'][1]['key'] === $ids[1] && $al['items'][2]['key'] === $ids[0]
  && $al['items'][0]['text'] === 'Eine Regel ohne Kennung <i>Test</i>.' && $al['items'][1]['hint'] === 'Mit Hinweis' && str_contains($m, 'Fassung ' . ($v0 + 1)), 'JSON speichern: neue Regel bekommt neue Kennung (nie wieder vergeben), Reihenfolge = JSON, genau eine neue Fassung');
$en = rz_compose_lang('webseite', 'en'); $fr = rz_compose_lang('webseite', 'fr'); $ja = rz_compose_lang('webseite', 'ja');
t($en[1]['text'] === 'English two.' && $en[1]['tr'] === 'ok' && $fr[1]['text'] === 'Français deux.' && $fr[1]['tr'] === 'ok' && $ja[1]['text'] === '日本語。' && $ja[1]['tr'] === 'ok', 'JSON: Übersetzungen aller drei Sprachen gespeichert, gegen den neuen deutschen Text aktuell');
// erneuter Export → Import = keine Änderung (jetzt mit allen Sprachen)
$exp1 = rz_json_text(rz_json_export('allgemein', 'sfw'));
admin_rz_post('rzj_check', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => $exp1]);
t(str_contains(admin_rz_post('rzj_save', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'vorschau' => $_SESSION['rzj_draft']['vorschau']]), 'Unverändert') && rz_set('allgemein', 'sfw')['version'] === $v0 + 1, 'Roundtrip mit allen Sprachen: unverändert');
// Objekt-Form + nur eine Übersetzung löschen; fehlende Regeln in en bleiben
$c2 = rz_set('allgemein', 'sfw')['items']; $ob = ['de' => [$ids[0] => ['titel' => $cur[0]['titel'], 'text' => $cur[0]['text'] . ' (neu gefasst)', 'symbol' => $cur[0]['icon']], $ids[1] => ['titel' => $cur[1]['titel'], 'text' => $cur[1]['text'], 'hinweis' => 'Mit Hinweis']], 'en' => [$ids[1] => ['titel' => '', 'text' => '', 'hinweis' => '']]];
admin_rz_post('rzj_check', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => $J($ob)]);
$m = admin_rz_post('rzj_save', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'vorschau' => $_SESSION['rzj_draft']['vorschau']]);
t(count(rz_set('allgemein', 'sfw')['items']) === 2 && array_column(rz_set('allgemein', 'sfw')['items'], 'key') === [$ids[0], $ids[1]] && (int)$db->query("SELECT COUNT(*) FROM rules_tr WHERE dienst = 'allgemein' AND bereich = 'sfw' AND sprache = 'en' AND ref = " . $db->quote($ids[1]))->fetchColumn() === 0,
  'JSON: Objekt-Form {rN: …}; Regel nicht mehr in de = entfernt; leere Übersetzung = gelöscht');
// ungültige Eingaben
$bad = fn(array $j, string $rx) => throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => $J($j)]), $rx);
$k0 = rz_set('allgemein', 'sfw')['items'][0];
$ok1 = ['titel' => 'T', 'text' => 'X'];
t($bad(['xx' => [$ok1]], '/Unbekannter Schlüssel oder unbekannte Sprache/') && $bad(['de' => [$ok1], 'zz' => ['r1' => $ok1]], '/unbekannte Sprache/') && $bad(['de' => [['titel' => 'a', 'text' => 'b', 'farbe' => 'rot']]], '/unbekanntes Feld/')
  && $bad(['de' => [['id' => 'r999', 'text' => 'b']]], '/gehört zu keiner Regel/') && $bad(['de' => [['id' => 'x1', 'text' => 'b']]], '/ungültig/') && $bad(['de' => [['id' => $k0['key'], 'text' => 'a'], ['id' => $k0['key'], 'text' => 'b']]], '/doppelt/')
  && $bad(['dienst' => 'mastodon', 'de' => [$ok1]], '/anderen Satz/') && $bad(['en' => ['r999' => $ok1]], '/Unbekannte Schlüssel/') && $bad(['en' => ['mastodon.r1' => $ok1]], '/Unbekannte Schlüssel/') && $bad(['de' => []], '/mindestens eine Regel/')
  && $bad(['de' => [['text' => str_repeat('x', RZ_MAX_TEXT + 1)]]], '/zu lang/') && $bad(['de' => [['titel' => 'ohne Text']]], '/Text fehlt/') && $bad(['de' => ['kaputt']], '/Objekt/') && throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => '{kaputt']), '/JSON/')
  && throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => 'sfw', 'json' => '{"de":[]}']), '/Unbekannter Regel-Satz/') && throws(fn() => admin_rz_post('rzj_save', ['dienst' => 'allgemein', 'bereich' => 'sfw']), '/Kein geprüfter Entwurf/'),
  'JSON: unbekannte Schlüssel/Sprachen/Felder, fremde Kennung, doppelt, anderer Satz, zu lang, Text fehlt, kaputt, kein Entwurf → abgelehnt');
// Entwurf eines anderen Satzes lässt sich nicht für einen anderen speichern
admin_rz_post('rzj_check', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => $J(['de' => [['id' => $k0['key'], 'titel' => 'Anderer Titel', 'text' => 'Anderer Text']]])]);
t(throws(fn() => admin_rz_post('rzj_save', ['dienst' => 'mastodon', 'bereich' => 'sfw']), '/anderen Satz/') && rz_set('allgemein', 'sfw')['items'][0]['text'] !== 'Anderer Text', 'Entwurf gilt nur für seinen Satz');
admin_rz_post('rzj_save', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'vorschau' => $_SESSION['rzj_draft']['vorschau']]);
$login($NO);
t(throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'allgemein', 'bereich' => 'sfw', 'json' => $J(['de' => [$ok1]])]), '/rules\.manage/') && throws(fn() => admin_rz_post('rze_save', ['dienst' => 'allgemein', 'r_text' => ['x']]), '/rules\.manage/')
  , 'ohne Recht: JSON, Editor abgelehnt');
$login($ED);

// ---------- Regel-Editor (jugendfrei): Seite + Speichern
$html = $view(['ansicht' => 'editor', 'dienst' => 'allgemein', 'bereich' => 'sfw']);
t(str_contains($html, 'class="panel sz-m rz-card"') && str_contains($html, 'data-act="rz-up"') && str_contains($html, 'aria-label="Regel 1 nach oben"') && str_contains($html, 'aria-label="Regel 1 löschen"') && str_contains($html, '＋ Hinweis')
  && str_contains($html, '＋ Regel hinzufügen') && str_contains($html, '<template data-rz-tpl>') && str_contains($html, 'name="r_id[0]"') && str_contains($html, 'data-rz-grow') && str_contains($html, 'name="back_q" value="ansicht=editor&amp;dienst=allgemein&amp;bereich=sfw"')
  && $noInline($html) && !str_contains($html, 'GhostStrip'), 'Regel-Editor: Karten sz-m, Knöpfe mit aria-label, Hinweis-Details, Hinzufügen, Vorlage, keine Inline-Skripte');
t(preg_match('/<label class="field"[^>]*>Symbol<\/label>/', $html) === 1 && str_contains((string)file_get_contents($root . '/assets/css/regeln-admin.css'), 'white-space: nowrap') && str_contains((string)file_get_contents($root . '/assets/css/regeln-admin.css'), '.rz-ib') && !str_contains($html, '<style'),
  'Regel-Editor: Beschriftung „Symbol“ bricht nicht um (CSS in eigener Datei)');
t(preg_match('/<details class="rz-hint"[^>]*>/', $html, $mh) === 1 && !str_contains($mh[0], ' open'), 'Hinweis eingeklappt, solange leer');
admin_rz_post('rz_save', ['dienst' => 'mastodon', 'r_titel' => ['Mit Hinweis'], 'r_text' => ['Text'], 'r_hint' => ['Ein Hinweis']]);
t(str_contains($view(['ansicht' => 'editor', 'dienst' => 'mastodon', 'bereich' => 'sfw']), '<details class="rz-hint" open>'), 'Hinweis offen, wenn gefüllt');
// Speichern über das Formular: Reihenfolge, neue Regel (r_id leer), Löschen, unverändert
$cur = rz_set('allgemein', 'sfw'); $vE = $cur['version'];
$ids = array_column($cur['items'], 'key');
t(str_contains(admin_rz_post('rze_save', ['dienst' => 'allgemein', 'r_id' => $ids, 'r_icon' => array_column($cur['items'], 'icon'), 'r_titel' => array_column($cur['items'], 'titel'), 'r_text' => array_column($cur['items'], 'text'), 'r_hint' => array_column($cur['items'], 'hint')]), 'Unverändert')
  && rz_set('allgemein', 'sfw')['version'] === $vE, 'Editor: unverändert speichern = keine neue Fassung');
$in = ['dienst' => 'allgemein', 'notiz' => 'Editor', 'r_id' => [5 => '', 2 => $ids[0]], 'r_icon' => [5 => '🆕', 2 => '🤝'], 'r_titel' => [5 => 'Zuerst', 2 => 'Danach'], 'r_text' => [5 => 'Neue Regel oben.', 2 => 'Alte Regel.'], 'r_hint' => [5 => '', 2 => '']];
$m = admin_rz_post('rze_save', $in);
$al = rz_set('allgemein', 'sfw');
t(str_contains($m, 'gespeichert') && $al['version'] === $vE + 1 && $al['items'][0]['text'] === 'Neue Regel oben.' && $al['items'][1]['key'] === $ids[0] && !in_array($al['items'][0]['key'], $ids, true) && $al['notiz'] === 'Editor', 'Editor: Reihenfolge der Felder, neue Regel ohne Kennung bekommt neue, Notiz');
t(throws(fn() => admin_rz_post('rze_save', ['dienst' => 'allgemein', 'r_id' => ['r999'], 'r_text' => ['x'], 'r_titel' => ['x'], 'r_icon' => [''], 'r_hint' => ['']]), '/passt nicht zur aktuellen Fassung/') && throws(fn() => admin_rz_post('rze_save', ['dienst' => 'allgemein', 'r_text' => ['']]), '/mindestens eine/')
  && throws(fn() => admin_rz_post('rze_save', ['dienst' => 'darkroom', 'r_text' => ['x']]), '/Unbekannt/') && throws(fn() => admin_rz_post('rze_save', ['dienst' => 'allgemein', 'r_text' => [str_repeat('x', RZ_MAX_TEXT + 1)]]), '/zu lang/'), 'Editor: fremde Kennung, leer, falscher Dienst, zu lang → abgelehnt');
$mid = $al['items'][0]['key'];
admin_rz_post('rze_save', ['dienst' => 'allgemein', 'r_id' => [$ids[0]], 'r_text' => ['Nur noch eine.'], 'r_titel' => ['Danach'], 'r_icon' => ['🤝'], 'r_hint' => ['']]);
t(array_column(rz_set('allgemein', 'sfw')['items'], 'key') === [$ids[0]] && rz_sfw_max_id('allgemein', rz_set('allgemein', 'sfw')['items']) >= (int)substr($mid, 1), 'Editor: Regel löschen (Kennung bleibt vergeben)');

// ---------- Übersicht
$html = $view([]);
t(str_contains($html, 'Alle veralteten verteilen') && str_contains($html, 'value="rz_dist_all"') && substr_count($html, 'value="rz_dist_all"') === 1 && str_contains($html, 'class="panel sz-m rz-set"') && str_contains($html, 'ansicht=editor&amp;dienst=allgemein&amp;bereich=sfw')
  && str_contains($html, 'ansicht=json') && str_contains($html, 'ansicht=fassungen') && preg_match('/>DE</', $html) === 1 && preg_match('/>EN[ <]/', $html) === 1 && preg_match('/>FR[ <]/', $html) === 1 && preg_match('/>JP[ <]/', $html) === 1
  && str_contains($html, 'Fassung ') && str_contains($html, 'zuletzt ') && preg_match('/<details[^>]*>\s*<summary class="rz-sum"><img[^>]*> Vorlagen/', $html) === 1 && $noInline($html) && !str_contains($html, 'rz-18-') && !str_contains($html, 'rz-12345'),
  'Übersicht (Regel-Team): Stand + EIN Verteilen-Knopf, Karte je Dienst mit Fassung/Zuletzt/Sprachen/Knöpfen, Vorlagen eingeklappt, keine 18+-Karten');
t(!str_contains($html, '<textarea') || preg_match('/<details[^>]*>(?:(?!<\/details>).)*<textarea/s', $html) === 1, 'Übersicht: Textfelder nur eingeklappt');
t(preg_match('/<span class="badge (green|gold|red)?"><svg class="gn-ui"[^>]*><use href="[^"]*#(ok|warnung|fehler|sanduhr)"><\/use><\/svg> /u', $html) === 1, 'Übersicht zeigt den Stand mit Symbol und Wort (nie nur Farbe)');
// Sprach-Abdeckung
$cv = rz_set_tr_stand('allgemein', 'sfw');
t(array_keys($cv) === ['en', 'fr', 'ja'] && $cv['en']['gesamt'] === count(rz_set('allgemein', 'sfw')['items']) && str_contains(rz_langs_html($cv), '>DE</span>'), 'Sprach-Abdeckung je Satz');
// Fassungen-Seite
$html = $view(['ansicht' => 'fassungen', 'dienst' => 'allgemein', 'bereich' => 'sfw']);
t(preg_match('/<h\d[^>]*>(?:<[^<>]*>|[^<>])*Fassungen|panel-title">(?:<[^<>]*>|[^<>])*Fassungen/', $html) === 1 && str_contains($html, 'rz_restore') && str_contains($html, 'name="back_q"'), 'Fassungen-Seite: Liste + Zurückholen');
// ungültige Ansicht → Übersicht
t(str_contains($view(['ansicht' => 'editor', 'dienst' => 'nix', 'bereich' => 'sfw']), 'Alle veralteten verteilen') && !str_contains($view(['ansicht' => 'editor', 'dienst' => 'darkroom', 'bereich' => '18']), 'rz18-strip_inhalte'), 'unbekannter Satz → Übersicht; 18+-Editor für Regel-Team leer');
t(str_contains($view(['ansicht' => 'json', 'dienst' => 'darkroom', 'bereich' => '18']), 'nur die Besitzerin') && !str_contains($view(['ansicht' => 'json', 'dienst' => 'darkroom', 'bereich' => '18']), $MARK), '18+-JSON-Seite für Regel-Team: gesperrt, kein 18+-Text');

// ---------- 18+: JSON je Satz nur mit denselben Prüfungen wie bisher
$bn = $nsfwLog('Regeln 18+: JSON Vorschau abgelehnt');
$login($EDSYS); $stepup();
t(throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $J(['de' => ['strip_inhalte' => 'x']])]), '/nur die Besitzerin/') && $nsfwLog('Regeln 18+: JSON Vorschau abgelehnt') === $bn + 1 && !isset($_SESSION['rzj_draft'])
  && throws(fn() => admin_rz_post('rzj_save', ['dienst' => 'darkroom', 'bereich' => '18']), '/Entwurf|nur die Besitzerin/'), '18+-JSON: Regel-Team (auch mit System) abgelehnt + 18+-Protokoll');
$login($OWN);
$M3 = 'JSON18-' . bin2hex(random_bytes(4));
$j18 = $J(['dienst' => 'darkroom', 'bereich' => '18', 'de' => ['strip_inhalte' => 'Nur eigene Bilder ' . $M3], 'en' => ['strip_inhalte' => 'Own pictures ' . $M3], 'fr' => ['strip_kommentare' => 'Commentaires ' . $M3]]);
t(throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $j18]), '/ohne zweiten Faktor|Zwei-Faktor|neu anmelden/') && !isset($_SESSION['rzj_draft']), '18+-JSON: Besitzerin ohne 2FA-Anmeldung → abgelehnt');
$stepup();
t(throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $J(['de' => ['a18_alter' => 'x']])]), '/Unbekannte Schlüssel \(de\): a18_alter/') && throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $J(['en' => ['schutz' => 'x']])]), '/Unbekannte Schlüssel/')
  && throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $J(['xx' => ['strip_inhalte' => 'x']])]), '/unbekannte Sprache/') && throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $J(['de' => ['strip_inhalte' => ['x']]])]), '/nur Text/')
  && throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $J(['bereich' => 'sfw', 'de' => ['strip_inhalte' => 'x']])]), '/anderen Satz/'), '18+-JSON: fremde Schlüssel, Schutzsatz, unbekannte Sprache, kein Text, anderer Bereich → abgelehnt');
$m = admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $j18]);
$html = $view(['ansicht' => 'json', 'dienst' => 'darkroom', 'bereich' => '18']);
t(str_contains($m, 'de: 0 neu, 1 geändert') && str_contains($html, 'Vorschau (nicht gespeichert)') && str_contains($html, $M3) && rz18_texts()['strip_inhalte'] !== 'Nur eigene Bilder ' . $M3, '18+-JSON: Vorschau nur für die Besitzerin, noch nicht gespeichert');
test_2fa_off();
t(throws(fn() => admin_rz_post('rzj_save', ['dienst' => 'darkroom', 'bereich' => '18']), '/ohne zweiten Faktor|Zwei-Faktor|neu anmelden/') && rz18_texts()['strip_inhalte'] !== 'Nur eigene Bilder ' . $M3 && isset($_SESSION['rzj_draft']), '18+-JSON speichern: ohne 2FA-Anmeldung abgelehnt (Entwurf bleibt)');
$stepup();
$m = admin_rz_post('rzj_save', ['dienst' => 'darkroom', 'bereich' => '18']);
t(str_contains($m, 'Gespeichert') && rz18_texts()['strip_inhalte'] === 'Nur eigene Bilder ' . $M3 && rz_tr_rows('darkroom', '18', 'en')['strip_inhalte']['inhalt'] === 'Own pictures ' . $M3 && rz_tr_rows('darkroom', '18', 'fr')['strip_kommentare']['inhalt'] === 'Commentaires ' . $M3
  && $nsfwLog('Regeln 18+: Texte gespeichert') >= 1 && $nsfwLog('Regeln 18+: Übersetzung gespeichert') >= 1 && (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE detail LIKE " . $db->quote('%' . $M3 . '%'))->fetchColumn() === 0, '18+-JSON: Deutsch + en/fr in einem Rutsch, 18+-Protokoll, nichts im allgemeinen Audit');
$exp18 = rz_json_text(rz_json_export('darkroom', '18'));
$vD = rz_set('darkroom', '18')['version']; $trD = (int)$db->query("SELECT COUNT(*) FROM rules_tr WHERE bereich = '18'")->fetchColumn();
admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $exp18]);
t(str_contains(admin_rz_post('rzj_save', ['dienst' => 'darkroom', 'bereich' => '18']), 'Unverändert') && rz_set('darkroom', '18')['version'] === $vD && (int)$db->query("SELECT COUNT(*) FROM rules_tr WHERE bereich = '18'")->fetchColumn() === $trD
  && json_decode($exp18, true)['de'] === array_intersect_key(rz18_texts(), json_decode($exp18, true)['de']) && array_keys(json_decode($exp18, true)['de']) === ['strip_inhalte', 'strip_einwilligung', 'strip_kommentare'], '18+-JSON-Roundtrip: unverändert, nur Schlüssel dieses Satzes');
$ex18 = json_encode(rz_json_export('darkroom', '18'), JSON_UNESCAPED_UNICODE);
t(!str_contains($ex18, RZ_18_SCHUTZ) && !str_contains($ex18, 'Gilt immer'), '18+-JSON enthält nie den Schutzsatz');
// 18+-Editor + Übersicht für die Besitzerin
$html = $view(['ansicht' => 'editor', 'dienst' => 'darkroom', 'bereich' => '18']);
t(str_contains($html, 'name="t[strip_inhalte]"') && !str_contains($html, 'name="r_titel') && str_contains($html, 'value="rz18_form"') && str_contains($html, 'name="back_q" value="ansicht=editor&amp;dienst=darkroom&amp;bereich=18"') && str_contains($html, 'class="panel sz-m rz-card"') && $noInline($html) && !str_contains($html, 'name="t[a18_alter]"'),
  '18+-Editor: nur Text je fester Schlüssel dieses Satzes');
t(!str_contains($html, 'name="password"') && !str_contains($html, 'name="code"'), '18+-Editor: keine Passwort-/2FA-Abfrage (Zentrale ohne doppelte 2FA)');
$m = admin_rz_post('rz18_form', ['t' => ['strip_inhalte' => 'Editor ' . $M3]]);
t(rz18_texts()['strip_inhalte'] === 'Editor ' . $M3 && str_contains($m, 'Gespeichert'), '18+-Editor speichert über rz18_form (Besitzerin, bestätigt)');
$html = $view([]);
$posSfw = strrpos($html, 'id="rz-sfw-discord"'); $posA18 = strpos($html, 'id="rz-18-allgemein"'); $pos18 = strpos($html, 'id="rz18"');
t($posSfw !== false && $pos18 !== false && $pos18 > $posSfw && $posA18 > $pos18 && substr_count($html, 'class="panel sz-m rz-set"') === count(RZ_SFW_DIENSTE) + count(rz_sets_18()) && str_contains($html, 'id="rz-18pp-allgemein"') && $noInline($html),
  'Übersicht (Besitzerin): 18+ als eigener Abschnitt ganz unten, Karte je 18+-Satz');
set_setting('discord_nsfw_off', '1');
$h1 = $view([]); $h2 = $view(['ansicht' => 'json', 'dienst' => 'darkroom', 'bereich' => '18']); $h3 = $view(['ansicht' => 'editor', 'dienst' => 'darkroom', 'bereich' => '18']);
t(throws(fn() => rz_json_export('darkroom', '18'), '/Not-Aus/') && throws(fn() => admin_rz_post('rzj_check', ['dienst' => 'darkroom', 'bereich' => '18', 'json' => $j18]), '/Not-Aus/') && str_contains($h1, 'Not-Aus ist an') && !str_contains($h1, 'id="rz-18-') && !str_contains($h1 . $h2 . $h3, $M3) && str_contains($h2, 'Not-Aus ist an') && str_contains($h3, 'Not-Aus ist an'),
  'Not-Aus: 18+-Teil gesperrt (Übersicht, JSON, Editor, Export, Prüfen)');
set_setting('discord_nsfw_off', '');

// ---------- 🔞 Anzeige wie rz18_guard: RootAdmin nur mit eigenem Verified 18+ (adult_mod_ok), Besitzerin immer
require_once $root . '/inc/modules/age18acc.php'; acc_schema();
$suOld = (string)@file_get_contents(SV_SUPERUSERS_FILE);
$RA = auth_create('rzroot' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access', 'rules.manage']), 'RootAdmin-Test');
file_put_contents(SV_SUPERUSERS_FILE, $suOld . "\n" . user_load($RA)['username'] . "\n");
$login($RA); $stepup(); $me = current_user(true);
$hO = $view([]); $hJ = $view(['ansicht' => 'json', 'dienst' => 'darkroom', 'bereich' => '18']); $hE = $view(['ansicht' => 'editor', 'dienst' => 'darkroom', 'bereich' => '18']);
t(rz_is_owner($me) && !rz18_may_view($me) && !str_contains($hO . $hJ . $hE, $M3) && !str_contains($hO, 'id="rz18"') && !str_contains($hO, 'id="rz-18-') && !str_contains($hE, 'name="t[strip_inhalte]"') && str_contains($hJ, 'Verified 18+')
  && throws(fn() => admin_rz_post('rz18_form', ['t' => ['strip_inhalte' => 'x']]), '/Verified 18\+/') && rz18_texts()['strip_inhalte'] === 'Editor ' . $M3,
  'RootAdmin ohne eigenes Verified 18+: 🔞-Teil weder sichtbar noch bearbeitbar (wie rz18_guard)');
acc18_apply($RA, 30, 'Persönlich bekannt (Test)', 'Besitzerin (Test)');
$me = current_user(true);
t(rz18_may_view($me) && str_contains($view(['ansicht' => 'editor', 'dienst' => 'darkroom', 'bereich' => '18']), 'name="t[strip_inhalte]"') && !str_contains($view([]), 'name="password"'),
  '👑 RootAdmin mit 2FA-Anmeldung + eigenem Verified 18+: 🔞-Teil sichtbar, keine Passwort-/2FA-Abfrage');
test_2fa_off(); $me = current_user(true);
t(!rz18_may_view($me) && !str_contains($view([]), 'id="rz18"'), 'RootAdmin ohne 2FA-Anmeldung: kein 🔞-Teil');
file_put_contents(SV_SUPERUSERS_FILE, $suOld);

// ---------- „Alle veralteten verteilen“
$clear(); $login($ED);
t(throws(fn() => admin_rz_post('rz_dist_all', []), '/Nichts verteilt/') && !$reqs(), 'Alle verteilen: Regel-Team ohne Server-Rechte → nichts');
$login($OWN); $stepup();
$stale = []; foreach (RZ_ZIELE as $z => [, $r18, , $dist]) if ($dist && in_array(rz_dist_state($z)['state'], ['veraltet', 'nie', 'fehler'], true)) $stale[] = RZ_AGENT_ARGS[$z];
$m = admin_rz_post('rz_dist_all', []);
$args = array_map(fn($x) => $x['arg'], $reqs()); sort($args); sort($stale);
$raw = ''; foreach (glob(SV_DIR . '/requests/*.json') as $f) $raw .= file_get_contents($f);
t($stale && $args === $stale && str_contains($m, 'Auftrag gegeben') && !str_contains($raw, $M3) && !str_contains($raw, 'Nur noch eine'), 'Alle veralteten verteilen: ein Auftrag je veraltetem Ziel (nur Zielnamen, nie Text)');
$clear();
foreach (RZ_ZIELE as $z => [, , , $dist]) if ($dist) rz_dist_put($z, rz_hash($z), 'ok');
t(str_contains(admin_rz_post('rz_dist_all', []), 'Alles aktuell') && !$reqs(), 'Alle verteilen: alles aktuell → nichts zu tun');
$login($ED); $clear();
rz_dist_put('mastodon', str_repeat('0', 64), 'ok');
$login($OWN);   // Anmeldung nur mit Passwort (test_2fa_off in $login)
$m = admin_rz_post('rz_dist_all', []);
$args = array_map(fn($x) => $x['arg'], $reqs());
t($args === ['mastodon'] && !in_array('darkroom', $args, true), 'Alle verteilen: 18+-Ziele nur mit 2FA-Anmeldung + 18+-Moderator, jugendfreie laufen auch ohne');
$clear();
} finally {
    if (getenv('KEEP_TMP')) echo "tmp: $tmp\n"; else rmrf($tmp);
}
echo "\n" . ($n - $fails) . "/$n ok\n";
exit($fails ? 1 : 0);
