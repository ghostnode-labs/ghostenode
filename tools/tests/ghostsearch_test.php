<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSearch: öffentliche Seite (Suchmaschinen-Auswahl, nichts vom geschützten Dienst für andere), Zugang zur eigenen Suche nur für die
 * Besitzerin bzw. per Einzelfreigabe (nie über Rollen, nie RootAdmin von selbst), Tor (Ticket, Sitzung, Grenzen, Entzug/Ablauf/Bann/
 * Abmelden ≤ 1 min, fail closed), Zentrale. Nur Testdaten, kein Netz.
 *   php tools/tests/ghostsearch_test.php   ·   php tools/ci/my.php tools/tests/ghostsearch_test.php
 */
require_once __DIR__ . '/_2fa.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngs-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/ghostsearch.php'; $_SERVER['REQUEST_METHOD'] = 'GET';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/sitenav.php';
require_once $root . '/inc/modules/ghostsearch.php';
require_once $root . '/inc/admin/ghostsearch_tab.php';
require_once $root . '/inc/modules/landing.php';
test_2fa_boot($tmp);
$log = $tmp . '/php.log'; ini_set('error_log', $log); ini_set('log_errors', '1');

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
$PW = 'Test-Passwort-123!';
set_setting('maintenance', '0'); set_setting('ghostsearch_on', '1'); set_setting('ghostsearch_day', ''); set_setting('ghostsearch_minute', '');

// ---------- Einstellung ----------
$KEY = str_repeat('Cd4', 22);
$conf = $tmp . '/search-tor.env';
$write = function (string $body, int $mode = 0640) use ($conf) { file_put_contents($conf, $body); chmod($conf, $mode); gs_conf(true); };
putenv('GN_SEARCH_CONF=' . $conf);
$good = "GS_HOST='search.site.test'\nGS_SITE='https://site.test'\nGS_KEY='$KEY'\n";
$write($good);
$C = gs_conf(true);
t($C !== null && $C['host'] === 'search.site.test', 'Einstellung gelesen (' . $engine . ')');
$write($good, 0644); t(gs_conf() === null, 'fail closed: Schlüssel für Andere lesbar');
$write("GS_HOST='site.test'\nGS_SITE='https://site.test'\nGS_KEY='$KEY'\n"); t(gs_conf() === null, 'fail closed: Such-Host = Webseite');
unlink($conf); gs_conf(true);
[$code] = gs_tor('pruefen', ['HTTP_HOST' => 'search.site.test'], [], []);
t($code === 503, 'fail closed: ohne Einstellung 503');
$write($good);

// ---------- Konten ----------
$OWN = auth_create('gsown' . $tag, $PW, 1, 'Besitzerin');
$owner = roles_owner_id();
$ADM = auth_create('gsadm' . $tag, $PW, 1, 'Admin');
$MEM = auth_create('gsmem' . $tag, $PW, (int)($db->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn() ?: 3), 'Mitglied');
$MEM2 = auth_create('gsmex' . $tag, $PW, (int)($db->query("SELECT id FROM roles WHERE name = 'Mitglied'")->fetchColumn() ?: 3), 'Zwei');
$SU = auth_create('gssu' . $tag, $PW, 1, 'Root');
file_put_contents(SV_SUPERUSERS_FILE, "gssu$tag\n");
test_2fa_account($owner); test_2fa_account($SU); test_2fa_account($ADM);
t($owner > 0 && $owner !== $ADM && roles_is_superuser(user_load($SU)), 'Testaufbau: Besitzerin, Admin, Mitglied, RootAdmin');

// ---------- Recht nur als Einzelfreigabe ----------
t(isset(PERMISSIONS['search.use']) && in_array('search.use', ROLE_SINGLE_ONLY_PERMS, true) && in_array('search.use', ROLE_GREY_PERMS, true) && in_array('search.use', UPERM_PLAIN, true), 'Recht search.use: nur Einzelfreigabe');
t((int)$db->query("SELECT COUNT(*) FROM role_permissions WHERE permission = 'search.use'")->fetchColumn() === 0, 'keine Rolle bekommt search.use (auch keine Migration)');
t(!in_array('search.use', roles_guest_permissions(true), true), 'Gäste nie');
t(!in_array('search.use', user_load($ADM)['permissions'], true) && !in_array('search.use', role_permissions(1, true), true), 'Admin-Systemrolle gibt das Recht nicht');
t(!in_array('search.use', user_load($SU)['permissions'], true) && !gs_allowed(user_load($SU)), 'RootAdmin hat es nicht von selbst');
t(!gs_allowed(user_load($MEM)) && !gs_allowed(null) && !gs_allowed(user_load($ADM)), 'Mitglied, Gast, Admin: kein Zugang');
t(in_array('search.use', user_load($owner)['permissions'], true) && gs_allowed(user_load($owner)) && gs_is_owner(user_load($owner)) && !gs_is_owner(user_load($SU)), 'Besitzerin: immer (RootAdmin ist nicht Besitzerin)');
// selbst eine per Hand eingetragene Rollen-Zeile wirkt nicht
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GsT' . $tag]); $RG = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$RG, 'search.use']);
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$MEM2, $RG]);
t(!in_array('search.use', user_load($MEM2)['permissions'], true) && !gs_allowed(user_load($MEM2)), 'eine Rolle mit dem Eintrag gibt trotzdem keinen Zugang');
$db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$MEM2, $RG]);
$db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$RG]);
roles_set_perms(user_load($owner), $RG, ['search.use', 'media.browse']);
t(!in_array('search.use', roles_raw_perms($RG), true) && in_array('media.browse', roles_raw_perms($RG), true), 'Rollen-Editor nimmt search.use nie an (auch bei der Besitzerin)');
t(roles_can_grant(user_load($owner), 'search.use') && !roles_can_grant(user_load($ADM), 'search.use') && !roles_can_grant(user_load($SU), 'search.use'), 'vergeben darf nur die Besitzerin');
$web = ['via' => 'web'];
t(throws(fn() => uperm_grant(user_load($ADM), $MEM, 'search.use', null, '', $web), '/gibt es nicht/'), 'Admin kann nicht freigeben');
test_2fa_session($SU);
t(throws(fn() => uperm_grant(user_load($SU), $MEM, 'search.use', null, '', $web), '/gibt es nicht/'), 'RootAdmin kann nicht freigeben');
t(!uperm_visible(user_load($ADM), 'search.use') && !uperm_visible(user_load($SU), 'search.use') && uperm_visible(user_load($owner), 'search.use'), 'im Rechte-Fenster sieht es nur die Besitzerin');
foreach ([$MEM, $SU] as $x) uperm_grant(user_load($owner), $x, 'grauzone.gruppe', null, '', $web);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant(user_load($owner), $MEM, 'search.use', null, 'Test', $web);
t(gs_allowed(user_load($MEM)) && !gs_allowed(user_load($MEM2)) && gs_deny_reason(user_load($MEM)) === '', 'Einzelfreigabe → Zugang nur für dieses Konto');
uperm_grant(user_load($owner), $SU, 'search.use', null, '', $web);
t(gs_allowed(user_load($SU)), 'RootAdmin nur mit Einzelfreigabe');
$pv = user_load($MEM); $pv['preview'] = 1;
$pvo = user_load($owner); $pvo['preview'] = 1;
t(!gs_allowed($pv) && !gs_allowed($pvo) && gs_deny_reason($pvo) === 'vorschau', '„Ansicht als Rolle“ sucht nicht');

// ---------- öffentliche Seite ----------
$page = function (int $uid, array $post = []) use ($root) {
    $_SESSION = [];
    if ($uid) test_2fa_session($uid);
    current_user(true);
    $_POST = $post; $_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
    ob_start();
    (static function () use ($root) { include $root . '/ghostsearch.php'; })();
    $_POST = []; $_SERVER['REQUEST_METHOD'] = 'GET';
    return (string)ob_get_clean();
};
/** Entscheidung der Seite beim Abschicken: → [Status, Ziel] (wie ghostsearch.php sie ausführt) */
$go = function (int $uid, array $post) : array {
    $_SESSION = [];
    if ($uid) test_2fa_session($uid);
    $d = gs_public_target($post, gs_link_url(current_user(true)));
    return [$d['code'], $d['url']];
};
$secret = '/search\.site\.test|eigene Suche|eigenen Suche|Einzelfreigabe|freigeschaltet|search\.use|category_general/i';
foreach (['Gast' => 0, 'Mitglied ohne Freigabe' => $MEM2, 'Admin' => $ADM] as $who => $uid) {
    $h = $page($uid);
    t(str_contains($h, 'id="gs-form" action="ghostsearch.php" method="post" target="_blank" rel="noopener noreferrer"') && str_contains($h, 'name="engine"') && str_contains($h, 'name="area"'), $who . ': Formular (auch ohne JS mit Wahl)');
    t(!preg_match($secret, $h), $who . ': nichts vom geschützten Dienst im HTML');
    t(str_contains($h, 'US-Anbieter (CLOUD Act)') && str_contains($h, '>Google<') && str_contains($h, 'Ecosia'), $who . ': US gekennzeichnet');
}
foreach (gs_engines() as $k => $e) foreach ($e['areas'] as $a => [$url]) if (!str_starts_with($url, 'https://')) t(false, "$k/$a nur https");
t(array_keys(gs_engines())[0] === 'qwant' && !gs_engines()['qwant']['us'] && gs_engines()['google']['areas']['web'][2] === ['safe' => 'active'] && gs_engines()['bing']['areas']['web'][2] === ['adlt' => 'strict']
    && gs_engines()['duckduckgo']['areas']['web'][2] === ['kp' => '1'], 'Standard Nicht-US, strenge Filter mitgegeben');
[$c, $loc] = $go(0, ['q' => 'katzen & hunde', 'engine' => 'qwant', 'area' => 'web']);
t($c === 303 && $loc === 'https://www.qwant.com/?q=katzen%20%26%20hunde', 'Gast: 303 zur gewählten Suchmaschine (' . $c . ' ' . $loc . ')');
[$c, $loc] = $go(0, ['q' => 'x', 'engine' => 'google', 'area' => 'images']);
t($c === 303 && $loc === 'https://www.google.com/search?safe=active&tbm=isch&q=x', 'Filter und Bereich in der Adresse');
[$c, $loc] = $go(0, ['q' => 'x', 'engine' => 'ecosia', 'area' => 'maps']);
t($c === 303 && str_starts_with($loc, 'https://www.openstreetmap.org/search?query=x'), 'Bereich ohne Angebot → passende Suchmaschine');
[$c, $loc] = $go(0, ['q' => 'x', 'engine' => 'own', 'area' => 'web']);
t($c === 303 && str_starts_with($loc, 'https://www.qwant.com/'), 'Gast kann die eigene Suche nicht wählen');
[$c, $loc] = $go($MEM, ['q' => 'KANARIENWORT', 'engine' => 'own', 'area' => 'images']);
t($c === 307 && $loc === 'https://search.site.test/search?category_images=on', 'Freigeschaltete: 307 zur eigenen Suche, Begriff nie in der Adresse');
// Suchsperre auf der öffentlichen Seite: für alle, auch Besitzerin
foreach (['Gast' => 0, 'Freigeschaltet' => $MEM, 'Besitzerin' => $owner] as $who => $uid) foreach (['qwant', 'google', 'own'] as $eng) {
    [$c, $loc] = $go($uid, ['q' => 'l o l i', 'engine' => $eng, 'area' => 'web']);
    t($c === 200 && $loc === '', $who . ' ' . $eng . ': gesperrte Suche wird nie weitergeleitet');
}
$h = $page($owner, ['q' => 'ロリKANARIEN', 'engine' => 'qwant', 'area' => 'web']);
t(str_contains($h, 'Diese Suche ist gesperrt.') && str_contains($h, 'https://kein-taeter-werden.de/') && str_contains($h, 'internet-beschwerdestelle.de') && !str_contains($h, 'ロリ') && !str_contains($h, 'KANARIEN'), 'Sperrseite ohne Wiederholung des Begriffs, mit Hilfsangebot');
t(str_contains($h, SB_NEUTRAL) === false, 'Stufe A: kein neutraler Zusatz');
$h = $page(0, ['q' => 'teen porn', 'engine' => 'qwant', 'area' => 'web']);
t(str_contains($h, '0800 22 55 530') && str_contains($h, 'href="tel:08002255530"') && str_contains($h, 'https://www.hilfe-portal-missbrauch.de/') && str_contains($h, 'https://takeitdown.ncmec.org/') && str_contains($h, 'US-Angebot'), 'Sperrseite nennt Anlaufstellen für Betroffene');
t(str_contains($h, SB_NEUTRAL) && strpos($h, SB_NEUTRAL) < strpos($h, 'kein-taeter-werden.de') && str_contains($h, 'internet-beschwerdestelle.de'), 'Stufe B: neutraler erster Satz, Hilfsangebot darunter');
foreach (['Freigeschaltet' => $MEM, 'Besitzerin' => $owner] as $who => $uid) {
    $h = $page($uid);
    t(str_contains($h, 'eigene Suche') && strpos($h, 'value="own" selected') !== false && strpos($h, 'value="own"') < strpos($h, 'value="qwant"'), $who . ': eigene Suche erster Eintrag und Standard');
}
t(str_contains($page($MEM), 'Grenzen: 200 Suchen') && !str_contains($page($owner), 'Grenzen:'), 'Grenzen nur für Freigeschaltete');
$pub = (string)file_get_contents($root . '/assets/js/ghostsearch.js') . (string)file_get_contents($root . '/docs/hilfe/de/ghostsearch.md');
t(!preg_match('/search\.use|eigene Suche|searxng|search\.<|\bown\b/i', $pub), 'JS und Hilfe nennen den geschützten Dienst nicht');
$_SESSION = []; current_user(true);
$menu = json_encode(sitenav_model(null), JSON_UNESCAPED_UNICODE) . json_encode(sitenav_model(user_load($MEM2)), JSON_UNESCAPED_UNICODE);
t(str_contains($menu, 'ghostsearch.php') && !str_contains($menu, 'search.site.test'), 'Menü: Seite für alle, keine Adresse des geschützten Dienstes');
t(isset(LANDING_SERVICES['search']) && LANDING_SERVICES['search'][7] === 'page:ghostsearch.php' && PAGE_DEFAULTS['ghostsearch.php'][4] === 'public' && in_array('search-gate.php', PAGE_IGNORE, true), 'Startseite und Register');
t(!str_contains((string)file_get_contents($root . '/inc/modules/status.php'), 'gs_conf') && !str_contains((string)file_get_contents($root . '/status.php'), 'GhostSearch'), 'Statusseite nennt die eigene Suche nicht');

// ---------- Zentrale ----------
t(gs_tab_visible(user_load($owner)) && !gs_tab_visible(user_load($ADM)) && !gs_tab_visible(user_load($SU)) && !gs_tab_visible($pvo) && !gs_tab_visible(null), 'Reiter nur für die Besitzerin');
t(throws(fn() => admin_gs_post('gs_settings', ['day' => '5', 'minute' => '5'], user_load($ADM))) && throws(fn() => admin_gs_post('gs_settings', ['day' => '5', 'minute' => '5'], user_load($SU))), 'Einstellen nur die Besitzerin');
ob_start(); admin_gs_view(user_load($ADM)); $x = ob_get_clean(); t($x === '', 'Ansicht für andere leer');
ob_start(); admin_gs_view(user_load($owner)); $x = ob_get_clean(); t(str_contains($x, 'gs_settings') && str_contains($x, '@gsmem' . $tag), 'Ansicht zeigt Grenzen und Freigaben');
t(throws(fn() => gs_settings_save(['day' => '-1', 'minute' => '5'], user_load($owner))) && throws(fn() => gs_settings_save(['day' => '5', 'minute' => 'x'], user_load($owner))), 'ungültige Grenzen abgelehnt');

// ---------- Tor ----------
$H = ['HTTP_HOST' => 'search.site.test', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
$hdr = fn(array $h, string $name) => implode("\n", array_values(array_filter($h, fn($l) => stripos($l, $name . ':') === 0)));
[$code, $h] = gs_tor('pruefen', $H, [], []);
t($code === 401, 'ohne Sitzung 401');
[$code, $h] = gs_tor('start', $H + ['GN_SEARCH_PATH' => '/search', 'REQUEST_URI' => '/search?q=KANARIENWORT'], [], []);
t($code === 302 && str_contains($hdr($h, 'Location'), 'https://site.test/search-gate.php?b=') && !str_contains(implode("\n", $h), 'KANARIENWORT'), 'ohne Sitzung: Weiterleitung ohne Suchbegriff');
[$code, $h] = gs_tor('start', $H + ['GN_SEARCH_PATH' => '/preferences'], [], []);
t(str_contains($hdr($h, 'Location'), '?r=preferences&b='), 'Rücksprung nur Einstellungen oder Start');
t(gs_clean_return('/search?q=x') === '/' && gs_clean_return('//evil') === '/' && gs_clean_return('/preferences') === '/preferences', 'Rücksprung nie mit Abfrage-Teil');
[$code] = gs_tor('pruefen', ['HTTP_HOST' => 'evil.test'] + $H, [], []);
t($code === 403, 'fremder Host 403');

$login = function (int $uid) use ($C) {   // Anmeldung auf der Webseite → Ticket → Einlass; liefert [Sitzungs-Cookie, Ticket, Bindung]
    $_SESSION = []; test_2fa_session($uid);
    $u = current_user(true);
    $raw = dr_b64u(random_bytes(32));
    $tok = gs_ticket_issue($u, current_session_id(), '/', $C, gs_bind_hash($raw));
    [$code, $h] = gs_tor('einlass', ['HTTP_HOST' => 'search.site.test', 'REQUEST_METHOD' => 'GET'], [GS_BIND_COOKIE => $raw], ['t' => $tok]);
    $c = '';
    foreach ($h as $l) if (preg_match('/^Set-Cookie: ' . preg_quote(GS_COOKIE, '/') . '=([A-Za-z0-9_-]{43});/', $l, $m)) $c = $m[1];
    return [$c, $tok, $raw, $code];
};
[$cm, $tok, $bind, $code] = $login($MEM);
t($code === 303 && $cm !== '', 'Einlass → 303 + Sitzungs-Cookie');
[$code] = gs_tor('einlass', $H, [GS_BIND_COOKIE => $bind], ['t' => $tok]);
t($code === 403, 'Ticket nur einmal');
$u = current_user(true); $raw = dr_b64u(random_bytes(32));
$tk = gs_ticket_issue($u, current_session_id(), '/', $C, gs_bind_hash($raw));
t(gs_ticket_redeem($tk, 'search.site.test', $C, dr_b64u(random_bytes(32))) === null && gs_ticket_redeem($tk, 'other.test', $C, $raw) === null
    && gs_ticket_redeem($tk, 'search.site.test', $C, $raw, time() + 61) === null && gs_ticket_redeem($tk . 'x', 'search.site.test', $C, $raw) === null, 'Ticket: Bindung, Host, Ablauf, Signatur');
t(gs_ticket_redeem($tk, 'search.site.test', $C, $raw) !== null, '… eigener Browser löst es ein');
$ck = [GS_COOKIE => $cm];
[$code, $h] = gs_tor('pruefen', $H, $ck, []);
t($code === 204 && $hdr($h, 'X-GN-Voll') === '', 'Freigeschaltete: durch, aber ohne „voll“');
[$co] = $login($owner);
[$code, $h] = gs_tor('pruefen', $H, [GS_COOKIE => $co], []);
t($code === 204 && $hdr($h, 'X-GN-Voll') === 'X-GN-Voll: 1', 'Besitzerin: alle Quellen');
t((int)$db->query('SELECT COUNT(*) FROM gs_sessions WHERE id = ' . $db->quote($cm))->fetchColumn() === 0, 'in der Datenbank nur Prüfsumme');

// Grenzen
set_setting('ghostsearch_day', '5'); set_setting('ghostsearch_minute', '3');
$now = intdiv(time(), 60) * 60 + 1;
$r = []; for ($i = 0; $i < 4; $i++) $r[] = gs_tor('suche', $H, $ck, [], $now)[0];
t($r === [204, 204, 204, 403], 'Minutengrenze: ' . implode(',', $r));
$r = []; for ($i = 0; $i < 4; $i++) $r[] = gs_tor('suche', $H, $ck, [], $now + 61)[0];
t($r === [204, 204, 403, 403], 'Tagesgrenze: ' . implode(',', $r));
t(gs_count($MEM, $now + 61) === 'tag' && gs_count($MEM, $now + 86400 + 3600) === '', 'neuer Tag → wieder frei');
$r = []; for ($i = 0; $i < 8; $i++) $r[] = gs_tor('suche', $H, [GS_COOKIE => $co], [], $now)[0];
t($r === array_fill(0, 8, 204), 'Besitzerin ohne Grenze');
[$code] = gs_tor('pruefen', $H, $ck, [], $now); t($code === 204, 'Seiten laden zählt nicht');
[$code, , $body] = gs_tor('grenze', $H, $ck, []); t($code === 429 && str_contains($body, 'Grenze'), 'Grenz-Seite');
set_setting('ghostsearch_day', ''); set_setting('ghostsearch_minute', '');

// Entzug, Ablauf, Bann, Abmelden, Wartung, Aus: spätestens nach GS_RECHECK (≤ 60 s)
t(GS_RECHECK <= 60, 'Neu-Prüfung höchstens alle 60 s');
$check = fn(string $c, int $plus = GS_RECHECK + 1) => gs_tor('pruefen', $H, [GS_COOKIE => $c], [], time() + $plus)[0];
uperm_grant(user_load($owner), $MEM, 'search.use', time() + 3600, '', $web);
[$c1] = $login($MEM);
$db->prepare("UPDATE user_permissions SET expires = ? WHERE user_id = ? AND permission = 'search.use'")->execute([time() - 1, $MEM]);
t($check($c1) === 401 && !gs_allowed(user_load($MEM)), 'abgelaufene Freigabe beendet die Sitzung');
uperm_grant(user_load($owner), $MEM, 'search.use', null, '', $web);
[$c2] = $login($MEM);
uperm_revoke(user_load($owner), $MEM, 'search.use', $web);
t($check($c2, 0) === 401, 'Entzug wirkt bei der nächsten Anfrage');
uperm_grant(user_load($owner), $MEM, 'search.use', null, '', $web);
[$c3] = $login($MEM);
$db->prepare("INSERT INTO bans (user_id, label, kind, start_at, state, created) VALUES (?, 'Test', 'perm', ?, 'active', ?)")->execute([$MEM, time(), time()]);
$ban = (int)$db->lastInsertId();
$db->prepare("INSERT INTO ban_links (ban_id, kind, value, created) VALUES (?, 'user', ?, ?)")->execute([$ban, (string)$MEM, time()]);
t($check($c3) === 401, 'Bann beendet die Sitzung');
$db->prepare('DELETE FROM ban_links WHERE ban_id = ?')->execute([$ban]); $db->prepare('DELETE FROM bans WHERE id = ?')->execute([$ban]);
[$c4] = $login($MEM);
$sid = current_session_id();
auth_logout();
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
t($check($c4, 0) === 401, 'Abmelden beendet die Sitzung sofort');
[$c5] = $login($MEM);
user_bump_sessions($MEM, true);
t($check($c5, 0) === 401, '„überall abmelden“ / Passwortwechsel beendet sie');
[$c6] = $login($MEM);
set_setting('maintenance', '1'); t($check($c6, 0) === 401 && $check($co, 0) === 204, 'Wartung: Freigeschaltete zu, Besitzerin nicht'); set_setting('maintenance', '0');
set_setting('ghostsearch_on', '0'); gs_recheck_all(); t($check($c6, 0) === 401 && $check($co, 0) === 204, 'Ausschalter gilt nur für Freigeschaltete'); set_setting('ghostsearch_on', '1');
[$c7] = $login($MEM);
$db->exec('UPDATE gs_sessions SET seen = seen - ' . (GS_IDLE + 10) . ', checked = checked');
t($check($c7, 0) === 401, 'Leerlauf beendet');
$db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$MEM]);
t(gs_deny_reason(user_load($MEM)) === 'gesperrt', 'gesperrtes Konto');
$db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$MEM]);
[$c8] = $login($MEM);
$db->exec('ALTER TABLE gs_sessions RENAME TO gs_sessions_weg');
t(gs_tor('pruefen', $H, [GS_COOKIE => $c8], [])[0] === 401, 'Datenbankfehler → zu');
$db->exec('ALTER TABLE gs_sessions_weg RENAME TO gs_sessions');

// Konto-Übernahme über neues Passwort / 2FA-Zurücksetzen: freigeschaltete Konten nur durch die Besitzerin
$mt = user_load($MEM);
t(uperm_takeover_why(user_load($ADM), $mt) !== '' && uperm_takeover_why(user_load($SU), $mt) !== '' && uperm_takeover_why(user_load($owner), $mt) === ''
    && uperm_takeover_why($mt, $mt) === '' && !preg_match('/GhostSearch|Suche/i', uperm_takeover_why(user_load($ADM), $mt)), 'Übernahme eines freigeschalteten Kontos nur durch die Besitzerin, ohne den Dienst zu nennen');
t(uperm_takeover_why(user_load($ADM), user_load($MEM2)) === '', 'andere Konten wie bisher');
// Konto-Export: nur Zahlen und Zeiten
require_once $root . '/inc/modules/me.php';
gs_count($MEM); $login($MEM);
$ex = me_export(user_load($MEM))['ghostsearch'] ?? [];
t(isset($ex['zaehler']['suchen_an_diesem_tag'], $ex['sitzungen'][0]['angemeldet']) && !preg_match('/wsid|[0-9a-f]{64}/', (string)json_encode($ex)), 'Konto-Export: Zähler und Sitzungs-Zeiten ohne Kennungen');
t(gs_export_user($MEM2) === [], 'ohne Daten kein Abschnitt');

// Aufräumen, Kontolöschung, keine Suchbegriffe
t(gs_cleanup(time() + 90000) >= 1 && (int)$db->query('SELECT COUNT(*) FROM gs_sessions')->fetchColumn() === 0, 'Aufräumen löscht Reste');
$dump = '';
foreach (['gs_tickets', 'gs_sessions', 'gs_usage'] as $tb) $dump .= json_encode($db->query("SELECT * FROM $tb")->fetchAll(PDO::FETCH_ASSOC));
$dump .= json_encode($db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC) ?: []);
t(!str_contains($dump, 'KANARIENWORT') && !str_contains((string)@file_get_contents($log), 'KANARIENWORT'), 'Suchbegriff nirgends in Datenbank oder Protokoll');
$gate = (string)file_get_contents($root . '/search-gate.php') . (string)file_get_contents($root . '/tools/suche-tor.php');
t(!preg_match('/REQUEST_URI|QUERY_STRING/', $gate) && !preg_match('/\$_GET\[\'q\'\]|\$_POST\[\'q\'\]/', $gate . file_get_contents($root . '/inc/modules/ghostsearch.php')), 'Tor und Einlass lesen nie die Suchanfrage');

// ---------- die zwei Listen sind unabhängig: gedachtes Recht, das NUR „einzeln vergeben“ ist (nicht „nur Besitzerin“) ----------
define('GN_TEST_SINGLE_ONLY', ['media.browse']);
$SU2 = auth_create('gssv' . $tag, $PW, 1, 'Root2');
file_put_contents(SV_SUPERUSERS_FILE, "gssu$tag\ngssv$tag\n");
test_2fa_account($SU2); test_2fa_session($SU2);
t(!in_array('media.browse', role_permissions(1, true), true), 'nur-einzeln: keine Systemrolle gibt es');
t(in_array('media.browse', user_load($SU2)['permissions'], true) && !in_array('search.use', user_load($SU2)['permissions'], true), 'nur-einzeln: RootAdmin behält es, das Besitzerin-Recht nicht');
t(roles_can_grant(user_load($SU2), 'media.browse') && uperm_visible(user_load($SU2), 'media.browse') && !roles_can_grant(user_load($SU2), 'search.use') && !uperm_visible(user_load($SU2), 'search.use'), 'nur-einzeln: RootAdmin sieht und darf es, search.use nicht');
uperm_grant(user_load($SU2), $MEM2, 'media.browse', null, '', $web);
t(in_array('media.browse', user_load($MEM2)['permissions'], true) && uperm_takeover_why(user_load($SU2), user_load($MEM2)) === '', 'nur-einzeln: RootAdmin vergibt es einzeln, Zugangsdaten wie sonst');
$nein = throws(fn() => roles_set_perms(user_load($owner), $RG, ['media.browse', 'search.use']), '/nur einzeln je Konto/');
roles_set_perms(user_load($owner), $RG, ['search.use']);   // Grauzone allein: still weggelassen
t($nein && roles_raw_perms($RG) === [], 'nur-einzeln: auch nie in eine Rolle');
// 18+-Rechte wie bisher: RootAdmin hat die nur-Besitzerin-Rechte über seinen Status, nur die Grauzone nicht
$p18 = user_load($SU2)['permissions'];
t(!array_diff(array_diff(ROLE_OWNER_GRANT_PERMS, ROLE_GREY_PERMS), $p18) && !array_intersect(ROLE_GREY_PERMS, $p18) && roles_can_grant(user_load($SU2), 'darkroom.access') && uperm_visible(user_load($SU2), 'darkroom.access'),
    '18+-Rechte beim RootAdmin unverändert (Status, vergeben, sichtbar); search.use nicht');
t(ROLE_GREY_PERMS === ['grauzone.gruppe', 'search.use', 'media.dl_twitch', 'media.dl_youtube', 'media.webhook', 'downloads.extra', 'medien.telegram', 'medien.ghostsky18'] && in_array('search.use', ROLE_OWNER_GRANT_PERMS, true) && in_array('search.use', ROLE_SINGLE_ONLY_PERMS, true), 'search.use steht in allen drei Listen');

echo "\n" . ($n - $fails) . "/$n Tests ok ($engine)\n";
rmrf($tmp);
exit($fails ? 1 : 0);
