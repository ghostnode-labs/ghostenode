<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für die Leiste (inc/core/sitenav.php) und die „Zentrale“ (admin.php, inc/admin/nav.php):
 * Gast / Mitglied / Admin sehen nur das Wichtige, „Mehr ▾“ gruppiert und nach Rechten gefiltert, 🐘 Sozial / 🎮 Panel nur mit
 * eingerichtetem Dienst + Recht, ungültige Dienst-Adressen → kein Eintrag, Budget/Con nur für die Besitzerin, Zentrale-Beschriftung.
 * Nur Testdaten – keine echten Konten.
 *   php tools/tests/sitenav_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/sitenav_test.php     (dasselbe gegen ein lokales Test-MySQL: $GLOBALS['__db_cfg'] vorher setzen)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnnav-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/events.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/oidc.php';
require $root . '/inc/admin/nav.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();   // CLI: Sitzung vor jeder Ausgabe

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
if (db_is_mysql()) { foreach (['oauth_codes', 'oauth_grants', 'oauth_apps'] as $tb) { try { $db->exec('DELETE FROM ' . $tb); } catch (Throwable $e) {} } }
set_setting('pelican_oidc_client', ''); set_setting('mastodon_oidc_client', '');
pages_sync();

$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['NavT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$pw = 'Test-Passwort-123!';
$OWNER = auth_account() ? (int)auth_account()['id'] : auth_create('owner' . bin2hex(random_bytes(3)), $pw, 1, 'Besitzerin');
$ADMIN2 = auth_create('adm' . bin2hex(random_bytes(3)), $pw, 1, 'Zweite Admin');
$MEM = auth_create('mem' . bin2hex(random_bytes(3)), $pw, $mkrole([]), 'Mitglied ohne Rechte');
$RICH = auth_create('rich' . bin2hex(random_bytes(3)), $pw, $mkrole(['vrcx.access', 'social.access', 'panel.access', 'budget.access', 'con.access']), 'Mitglied mit Rechten');
$as = function (?int $uid): ?array {
    if ($uid === null) { unset($_SESSION['auth']); current_user(true); return null; }
    $x = user_load($uid);   // wie auth_start_session(), nur ohne neue Sitzungs-ID (CLI hat schon Ausgabe)
    $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)];
    return current_user(true);
};
$keys = fn(array $m) => array_column($m['main'], 'key');
$tiles = function (array $m): array { $o = []; foreach ($m['groups'] as $g => [, , , $items]) foreach ($items as $i) $o[$i['key']] = $g . ($i['dup'] ? ':dup' : ''); return $o; };
$hrefs = fn(array $m) => array_column($m['search'], 'h');

// ---------- Gast ----------
$u = $as(null);
$m = sitenav_model($u); $tl = $tiles($m);
t($keys($m) === ['downloads.php', 'market.php', 'events.php', 'changelog.php'], 'Gast: Leiste = Downloads · Marktplatz · Events · Changelog (' . $engine . ')');
t(!isset($tl['budget.php']) && !isset($tl['conplan.php']) && !in_array('budget.php', $hrefs($m), true) && !in_array('conplan.php', $hrefs($m), true), 'Gast: Budget/Con weder in „Mehr“ noch in der Suche');
t(($tl['market.php'] ?? '') === 'creator:dup' && ($tl['changelog.php'] ?? '') === 'news:dup' && !isset($tl['downloads.php']), 'Gast: Leisten-Einträge nur als Doppel in ihrer Gruppe (Downloads bleibt immer in der Leiste)');
t(($tl['contests.php'] ?? '') === 'community' && ($tl['poster.php'] ?? '') === 'creator' && ($tl['Roadmap.php'] ?? '') === 'news' && ($tl['wiki.php'] ?? '') === 'community' && ($tl['tutorials.php'] ?? '') === 'creator', 'Gast: frühere Hauptpunkte gruppiert (Wettbewerbe, Poster, Roadmap, Steckbriefe, Tutorials)');
$lock = null; foreach ($m['groups'] as [, , , $items]) foreach ($items as $i) if ($i['key'] === 'creatorboard.php') $lock = $i['lock'];
t($lock === true, 'Gast: „nur nach Anmeldung“-Seite mit 🔒');
t(!isset($tl['admin.php']) && !isset($tl['postfach.php']) && !isset($tl['pma.php']) && !isset($tl['nsfw.php']) && !isset($tl['backup.php']) && !isset($tl['nexus.php']), 'Gast: Zentrale/Postfach/phpMyAdmin nicht in „Mehr“, Seiten mit eigenem Recht (18+, Backup, VRC Nexus) auch nicht mit 🔒');
t(count($m['groups']) >= 4 && count($m['groups']) <= 8 && array_key_first($m['groups']) === 'community', 'Gast: wenige Gruppen mit Überschrift (' . implode(', ', array_keys($m['groups'])) . ')');
$short = true; foreach ($m['groups'] as [, , , $items]) foreach ($items as $i) if (mb_strlen($i['short']) > 49) $short = false;
t($short, 'jede Kachel: kurze Beschreibung (≤ 48 Zeichen)');
$html = sitenav_html();
t(str_contains($html, 'Anmelden') && !str_contains($html, 'class="gn-mail') && !str_contains($html, '> Zentrale'), 'Gast-HTML: „Anmelden“, kein Postfach, keine Zentrale');
t(!preg_match('/class="[^"]*\b(ad-|ads-|banner|sponsor)/', $html), 'keine Klassen, die Werbeblocker ausblenden (ad-, ads-, banner, sponsor)');
t(substr_count($html, 'class="gn-grp ') === count($m['groups']) && str_contains($html, '<h2 id="gn-grp-community">'), 'Gast-HTML: Gruppen mit Überschriften (auch im Burger-Menü)');

// ---------- Mitglied ohne Rechte ----------
$u = $as($MEM);
$m = sitenav_model($u); $tl = $tiles($m);
t($keys($m) === ['dashboard.php', 'downloads.php', 'events.php'], 'Mitglied ohne Rechte: Dashboard · Downloads · Events (kein VRC Nexus ohne vrcx.access, kein Sozial/Panel)');
t(!isset($tl['nexus.php']) && !isset($tl['budget.php']) && !isset($tl['conplan.php']) && !isset($tl['backup.php']), 'Mitglied: nichts in „Mehr“, was es nicht öffnen darf (VRC Nexus, Budget, Con, Backup)');
t(isset($tl['market.php']) && isset($tl['changelog.php']) && ($tl['events.php'] ?? '') === 'community:dup', 'Mitglied: Marktplatz + Changelog in „Mehr“, Events als Doppel');
$html = sitenav_html();
t(str_contains($html, 'href="postfach.php"') && str_contains($html, 'aria-label="Postfach"') && !str_contains($html, 'gn-mail"><b>'), 'Mitglied-HTML: 📬 Postfach immer da, ohne Zähler bei 0 ungelesen');
t(str_contains($html, '<a class="gn-user" href="admin.php"') && (str_contains($html, '> Zentrale') || (bool)preg_match('#<img class="gn-av" src="avatar\.php\?u=\d+&amp;s=64&amp;[^"]+" width="22" height="22" alt=""[^>]*>Zentrale</a>#', $html)) && !str_contains($html, 'Anmelden'), 'Mitglied-HTML: EIN hervorgehobenes Element „Zentrale“ (mit Profilbild, 9.6) → admin.php');

// ---------- Sozial / Panel: nur mit eingerichtetem Dienst + Recht ----------
$u = $as($RICH);
sitenav_service_urls(true);
t(!array_intersect(['@social', '@panel'], $keys(sitenav_model($u))), 'mit Recht, aber Dienst nicht eingerichtet → kein Sozial/Panel');
$mst = oidc_mastodon_client('https://social.site.test/auth/auth/openid_connect/callback');
$pel = oidc_pelican_client('https://panel.site.test/auth/oauth/callback/ghostnode');
sitenav_service_urls(true);
$m = sitenav_model($u);
$main = array_column($m['main'], 'href', 'key');
t($keys($m) === ['dashboard.php', 'nexus.php', '@social', '@panel', 'downloads.php', 'events.php'], 'mit Rechten: Dashboard · VRC Nexus · Sozial · Panel · Downloads · Events');
t(($main['@social'] ?? '') === 'https://social.site.test/' && ($main['@panel'] ?? '') === 'https://panel.site.test/', 'Adressen aus der OIDC-App: https://<host>/');
$html = sitenav_html();
t(str_contains($html, 'href="https://social.site.test/" data-h="2" rel="noreferrer"') && (bool)preg_match('#<img class="gn-pi" src="assets/img/pages/ghostservers\.svg[^>]*> GhostServers</a>#', $html), 'HTML: Sozial/Panel-Links (ohne Referrer)');
$l = array_column(admin_member_links($u), 2, 1);
t(($l['Sozial'] ?? '') === 'https://social.site.test/' && ($l['Panel'] ?? '') === 'https://panel.site.test/' && ($l['Postfach'] ?? '') === 'postfach.php', 'Zentrale „Mein Bereich“: Postfach, Sozial, Panel');
$u = $as($MEM);
t(!array_intersect(['@social', '@panel'], $keys(sitenav_model($u))) && !isset(array_column(admin_member_links($u), 2, 1)['Sozial']), 'Dienst eingerichtet, aber ohne Recht → kein Sozial/Panel (Leiste + Zentrale)');
t($keys(sitenav_model(null)) === ['downloads.php', 'market.php', 'events.php', 'changelog.php'], 'Gast sieht Sozial/Panel nie');

// ungültige Adressen → kein Eintrag; Rückfall auf die einzige https-Weiterleitung
$u = $as($RICH);
$set = function (string $cid, string $home, array $red) use ($db) { $db->prepare('UPDATE oauth_apps SET homepage = ?, redirects = ? WHERE client_id = ?')->execute([$home, json_encode($red), $cid]); sitenav_service_urls(true); };
$cases = [
    ['javascript:alert(1)', ['http://social.site.test/cb'], ''],
    ['https://social.site.test/pfad', ['https://evil.test/a', 'https://evil2.test/b'], ''],
    ['https://SOCIAL.site.test', ['https://Social.site.test/cb'], ''],
    ['https://social.site.test" onclick="x', ['https://ok.site.test/cb'], 'https://ok.site.test/'],
    ['', ['https://social.site.test:8443/cb'], ''],
    ['https://-bad.test', [], ''],
    ['https://a..b.test/', [], ''],
    ['https://social2.site.test', [], 'https://social2.site.test/'],
];
foreach ($cases as [$home, $red, $want]) { $set($mst['client_id'], $home, $red); t(sitenav_service_urls()['social'] === $want, 'Dienst-Adresse „' . $home . '“ / ' . json_encode($red) . ' → ' . ($want !== '' ? $want : 'kein Eintrag')); }
$set($mst['client_id'], 'https://social.site.test', []);
t(sitenav_service_urls()['social'] === 'https://social.site.test/','gültige Startseite ohne Schrägstrich → normalisiert');
set_setting('mastodon_oidc_client', 'gnc_000000000000000000000000'); sitenav_service_urls(true);
t(sitenav_service_urls()['social'] === '' && sitenav_service_urls()['panel'] === 'https://panel.site.test/', 'App gelöscht/unbekannt → kein Sozial (Panel unberührt)');
set_setting('mastodon_oidc_client', 'kaputt'); sitenav_service_urls(true);
t(sitenav_service_urls()['social'] === '', 'ungültige client_id in der Einstellung → kein Eintrag, keine Ausnahme');
set_setting('mastodon_oidc_client', $mst['client_id']);
$set($mst['client_id'], 'https://social.site.test', []);

// ---------- Budget / Con: nur die Besitzerin ----------
$priv = function (?int $uid) use ($as, $tiles, $hrefs) { $u = $as($uid); $m = sitenav_model($u); $tl = $tiles($m); return [$tl['budget.php'] ?? null, $tl['conplan.php'] ?? null, in_array('budget.php', $hrefs($m), true), page_visible_in_index(page_get('budget.php') ?: [], false), array_key_first($m['groups'])]; };
[$b, $c, $s, $v, $first] = $priv($OWNER);
t($b === 'private' && $c === 'private' && $s && $v && $first === 'private', 'Besitzerin: Budget + Con in eigener Gruppe „🔒 Privat“ (zuerst), in Suche und Index');
[$b, $c, $s, $v] = $priv($ADMIN2);
t($b === null && $c === null && !$s && !$v, 'zweite Administratorin (alle Rechte): Budget/Con nirgends im Menü, Index oder Suche');
[$b, $c, $s, $v] = $priv($RICH);
t($b === null && $c === null && !$s && !$v, 'Mitglied MIT budget.access/con.access: trotzdem nicht im Menü (private Seiten)');
require_once __DIR__ . '/../../inc/core/widgets.php';
$wm = ['permission' => 'budget.access', 'owner' => true];
$as($OWNER); $wo = widget_allowed($wm); $as($ADMIN2); $wa = widget_allowed($wm); $as($RICH); $wr = widget_allowed($wm);
t($wo && !$wa && !$wr, 'Widgets Budget/Con: nur für die Besitzerin (nicht zweite Admin, nicht Mitglied mit Recht)');
$src = (string)file_get_contents(__DIR__ . '/../../budget.php');
t(preg_match('/require_permission\([^)]*\);\s*\n[^\n]*\n[^\n]*page_is_site_owner\(\)\) render_notice_page\(403/', $src) === 1, 'budget.php: direkter Aufruf nur für die Besitzerin (403 sonst)');
// Con-Rechner: die eine Zugangsprüfung liegt in inc/modules/conplan/access.php
require_once __DIR__ . '/../../inc/modules/conplan/access.php';
$as($OWNER); $ao = con_access(); $as($ADMIN2); $aa = con_access(); $as($RICH); $ar = con_access(); $as($OWNER);
t($ao === $OWNER && $aa === 0 && $ar === 0, 'conplan.php: Zugang nur für die Besitzerin (con_access)');
t(page_is_site_owner(user_load($OWNER)) && !page_is_site_owner(user_load($ADMIN2)) && !page_is_site_owner(null), 'page_is_site_owner: nur das erste Administrator-Konto');
$as($ADMIN2);
t(!in_array('budget.php', array_column(admin_quick_actions(), 2), true), 'Zentrale-Schnellaktionen: Budget nur für die Besitzerin');
$as($OWNER);
t(in_array('budget.php', array_column(admin_quick_actions(), 2), true), 'Besitzerin: Budget in den Schnellaktionen');

// ---------- Admin ----------
$u = $as($ADMIN2);
$m = sitenav_model($u);
t($keys($m) === ['dashboard.php', 'nexus.php', '@social', '@panel', 'downloads.php', 'events.php'], 'Admin: gleiche kurze Leiste wie Mitglieder mit Rechten');
t(in_array('admin.php', $hrefs($m), true) && !isset($tiles($m)['admin.php']), 'Admin: Zentrale in der Suche, nicht als Kachel');

// ---------- Zentrale: Gruppen + Beschriftung ----------
$memTabs = ['account' => ['👤', 'Mein Konto', null]];
t(array_keys(admin_nav_groups($memTabs)) === ['account'] && admin_nav_groups($memTabs)['account'][1] === 'Mein Bereich', 'Zentrale (Mitglied): nur „Mein Bereich“');
$admTabs = ['overview' => [], 'users' => [], 'audit' => [], 'zzz_neu' => [], 'account' => []];
$g = admin_nav_groups($admTabs);
t(array_key_first($g) === 'account' && array_keys($g) === ['account', 'start', 'people', 'system', 'more'] && in_array('account', ADMIN_NAV_MINE, true), 'Zentrale (Admin): „Mein Bereich“ zuerst, dann Verwaltungs-Gruppen, Neues unter „Weitere“');
$src = (string)file_get_contents($root . '/admin.php');
t(str_contains($src, '<title>Zentrale · GhostNode</title>') && str_contains($src, '<small>Zentrale</small>') && str_contains($src, 'gna-crumb">Zentrale<?php') && !str_contains($src, 'ADMIN CORE'), 'admin.php: Titel, Untertitel und Brotkrume „Zentrale“');
t(str_contains($src, '<span class="gna-sec-t">Verwaltung</span>') && str_contains($src, 'admin_member_links($me, true)'), 'admin.php: Überschrift „Verwaltung“ + Schnellzugriff in „Mein Konto“');
t(str_contains($src, "return \$t[2] === null || count(array_filter((array)\$t[2], 'can')) > 0;"), 'admin.php: Rechte-Filter der Bereiche unverändert');
$tq = array_column(admin_member_links(user_load($MEM), true), 2);
t($tq === ['me.php', 'postfach.php', 'dashboard.php', 'downloads.php'], 'Schnellzugriff (Mitglied ohne Rechte): Profil, Postfach, Dashboard, Downloads');

// ---------- ohne Datenbank: Leiste wirft nie ----------
t(sitenav_target('@social', 'social.access', null) === '' && sitenav_target('downloads.php', null, null) === 'downloads.php', 'sitenav_target: ohne Konto kein Dienst');

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
@array_map('unlink', glob($tmp . '/sess_*') ?: []);
exit($fails ? 1 : 0);
