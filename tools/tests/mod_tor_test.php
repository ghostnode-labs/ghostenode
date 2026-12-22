<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 18+-Einträge in der Community-Moderation nur für wirksame 18+-Moderatoren (adult_mod_ok) – Listen, Zähler, Bilder, Protokoll, Aktionen;
 * Zentrale, Webseite (nexusweb), App-Schlüssel (nexuscomm.php), Chaträume, Auto-Moderation. Dazu ein Wächter gegen fest gesetzte Freigaben im Code.
 *   php tools/tests/mod_tor_test.php                    (SQLite)
 *   php tools/ci/my.php tools/tests/mod_tor_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnmodtor-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/sv/requests', 0700, true); mkdir($tmp . '/sv/results', 0700, true);
define('DATA_DIR', $tmp . '/data'); define('SV_DIR', $tmp . '/sv'); define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$cfg = $GLOBALS['__db_cfg'] ?? null;
$_SERVER['REMOTE_ADDR'] = '203.0.113.71'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/admin.php';
$okp = sodium_crypto_sign_keypair(); $OSK = sodium_crypto_sign_secretkey($okp);   // Test-Schlüssel nur für diesen Lauf
putenv('NEXUS_WARN_TEST_PUBKEY=' . base64_encode(hex2bin('302a300506032b6570032100') . sodium_crypto_sign_publickey($okp)));
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/admin/nexus_tabs.php';
require_once $root . '/inc/admin/am_tab.php';
require_once $root . '/inc/admin/nav.php';
require_once $root . '/inc/modules/nexusweb.php';
require_once $root . '/inc/modules/clubs.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function msg(callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function mod_key(string $vid): string { global $OSK; $b = b64u(json_encode(['v' => 1, 'id' => 't' . substr(md5($vid), 0, 8), 'uid' => $vid, 'f' => ['mod'], 'iat' => time(), 'exp' => 0])); return 'NXK1.' . $b . '.' . b64u(sodium_crypto_sign_detached($b, $OSK)); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); $v = nc_db();
require_once $root . '/inc/modules/gcqueer.php'; gq_schema();
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0');
file_put_contents(SV_DIR . '/status.json', json_encode(['time' => time(), 'otp' => false, 'approvers' => ['state' => 'aus', 'count' => 0, 'fps' => [], 'error' => '']]));

// ---------- Personen ----------
$tag = bin2hex(random_bytes(3)); $PW = 'Test-Passwort-123!';
$owner = auth_account(); if (!$owner) { auth_create('mtown' . $tag, $PW, 1, 'Besitzerin'); $owner = auth_account(); }
$role = function (string $nm, array $perms) use ($db, $tag): int {
    $db->prepare("INSERT INTO roles (name, description, color, kind, position) VALUES (?, '', '#38d5e6', 'normal', 3)")->execute([$nm . $tag]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$base = ['admin.access', 'nexus.community', 'automod.review', 'community.use'];
$rN = $role('MtNormal', $base); $r18 = $role('Mt18', array_merge($base, ['adult.moderate']));
$U = ['own' => (int)$owner['id'], 'norm' => auth_create('mtnorm' . $tag, $PW, $rN), 'mod18' => auth_create('mtm' . $tag, $PW, $r18), 'mod0' => auth_create('mtz' . $tag, $PW, $r18),
      'root' => auth_create('mtroot' . $tag, $PW, 1), 'root0' => auth_create('mtrz' . $tag, $PW, 1), 'aut' => auth_create('mtaut' . $tag, $PW, 2)];
file_put_contents(SV_SUPERUSERS_FILE, "# Test\n" . user_load($U['root'])['username'] . "\n" . user_load($U['root0'])['username'] . "\n");
$vid = fn(string $c) => 'usr_' . substr(md5($c . $tag), 0, 8) . '-1111-2222-3333-444444444444';
foreach ($U as $k => $id) {
    $v->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$id, $vid($k), 'VR ' . $k, '', time()]);
    $v->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 1, 0)")->execute([$vid($k), 'VR ' . $k, time(), time()]);
}
$v18 = fn(string $k, bool $on = true) => $v->prepare("UPDATE nexus_accounts SET age_src = 'web', age_status = ?, age_checked = ?, age_until = ? WHERE vrc_id = ?")->execute([$on ? '18+' : '', $on ? time() : 0, $on ? time() + 86400 : 0, $vid($k)]);
$v18('mod18'); $v18('root'); $v18('norm');   // „norm“: selbst Verified 18+ und NSFW an, aber ohne das Recht

// ---------- Inhalte ----------
$S18 = 'GEHEIM' . $tag; $SFW = 'HARMLOS' . $tag; $AU = $vid('au18x'); $AUS = $vid('ausfw');
foreach ([$AU, $AUS] as $a) $v->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '', 0, 0, 0, 0)")->execute([$a, $a === $AU ? 'Name' . $S18 : 'Name' . $SFW, time(), time()]);
$post = function (string $rating, string $status = 'visible', array $media = [], int $room = 0) use ($v, $AU, $AUS, $S18, $SFW): int {
    $v->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, ?, ?, ?, 0, ?, 0, ?, '', ?, '')")
        ->execute([$rating === 'nsfw' ? $AU : $AUS, $rating, ($rating === 'nsfw' ? $S18 : $SFW) . ' Text', json_encode($media), time(), $status, $room]);
    return (int)$v->lastInsertId();
};
$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
$media = function (string $rating, string $status = 'pending') use ($v, $gif, $AU, $AUS): string {
    $id = bin2hex(random_bytes(12)); file_put_contents(nc_dir() . '/' . $id . '.bin', $gif);
    $v->prepare("INSERT INTO comm_media (id, owner, mime, size, rating, status, created) VALUES (?, ?, 'image/gif', ?, ?, ?, ?)")->execute([$id, $rating === 'nsfw' ? $AU : $AUS, strlen($gif), $rating, $status, time()]);
    return $id;
};
$report = function (int $pid, string $reason, int $prio = 0) use ($v, $vid): int {
    $v->prepare("INSERT INTO comm_reports (post_id, reporter, reason, created, status, resolver, result, prio) VALUES (?, ?, ?, ?, 'open', '', '', ?)")->execute([$pid, $vid('melder'), $reason, time(), $prio]);
    return (int)$v->lastInsertId();
};
$col = function (string $sql, array $p = []) use ($v) { $s = $v->prepare($sql); $s->execute($p); $x = $s->fetchColumn(); $s->closeCursor(); return $x; };
$st = fn(int $id) => (string)$col('SELECT status FROM comm_posts WHERE id = ?', [$id]);
$rst = fn(int $id) => (string)$col('SELECT status FROM comm_reports WHERE id = ?', [$id]);
$mst = fn(string $id) => (string)$col('SELECT status FROM comm_media WHERE id = ?', [$id]);

$m18 = $media('nsfw'); $mSfw = $media('sfw');
$p18 = $post('nsfw'); $r18a = $report($p18, 'GRUND ' . $S18, 1);
$pS = $post('sfw'); $rS = $report($pS, 'GRUND ' . $SFW);
$w18 = $post('nsfw', 'pending', [$m18]); $wS = $post('sfw', 'pending');
$mix = $post('sfw', 'pending', [$media('nsfw', 'ok')]);   // SFW eingestuft, Bild aber 18+ → zählt als 18+-Eintrag
nw_log('web:x', 'Mod: Beitrag ausgeblendet', $AU, '#' . $p18 . ' – ' . $S18);
nw_log('web:x', 'Mod: Beitrag ausgeblendet', $AUS, '#' . $pS . ' – ' . $SFW);
nw_log('web:x', 'Mod: Bild freigegeben', $AU, $m18);
nw_log('web:x', 'Mod: Meldung erledigt', '', '#' . $r18a);
nw_log('web:x', 'Mod: als NSFW umgestuft', $AU, '#' . $p18);
$v->prepare('INSERT INTO comm_world_notes (world_id, author, text, created, updated) VALUES (?, ?, ?, ?, ?)')->execute(['wrld_' . substr($AU, 4), $AU, $S18 . ' Welt', time(), time()]);

// Sitzung einer Person (Zentrale, 2FA); $preview = Rolle für „Ansicht als Rolle“
$as = function (string $k, int $preview = 0) use ($U): void { unset($_SESSION['auth']); test_2fa_session($U[$k]); if ($preview) $_SESSION['auth']['preview'] = $preview; else unset($_SESSION['auth']['preview']); current_user(true); };
$view = function (string $tab, array $get = []): string { $_GET = $get; ob_start(); try { admin_nexus_view($tab); } finally { $h = (string)ob_get_clean(); $_GET = []; } return $h; };
$amview = function (): string { ob_start(); admin_am_view('automod'); return (string)ob_get_clean(); };
$HINT = 'Weitere Einträge warten auf berechtigte Moderation';
$kpi = fn(string $h, string $l) => preg_match('~<span class="k">' . preg_quote($l, '~') . '</span><span class="v">(\d+)</span>~', $h, $m) ? (int)$m[1] : -1;
$leak = fn(string $h) => str_contains($h, $S18) || str_contains($h, $AU) || str_contains($h, $m18);

// ---------- 1. Listen und Zähler ----------
$cases = [ // Name, Konto, Vorschau-Rolle, Not-Aus, darf 18+?
    ['normale Moderation (selbst Verified 18+)', 'norm', 0, false, false], ['18+-Moderator mit Verified 18+', 'mod18', 0, false, true], ['18+-Moderator ohne Verified 18+', 'mod0', 0, false, false],
    ['Besitzerin', 'own', 0, false, true], ['RootAdmin mit Verified 18+', 'root', 0, false, true], ['RootAdmin ohne Verified 18+', 'root0', 0, false, false],
    ['Ansicht als Rolle (18+-Moderator)', 'mod18', $r18, false, false], ['Ansicht als Rolle (Besitzerin)', 'own', 1, false, false],
    ['Not-Aus: 18+-Moderator', 'mod18', 0, true, false], ['Not-Aus: RootAdmin', 'root', 0, true, false], ['Not-Aus: Besitzerin', 'own', 0, true, true]];
foreach ($cases as [$nm, $k, $pv, $panic, $may]) {
    set_setting('discord_nsfw_off', $panic ? '1' : ''); $as($k, $pv);
    t(nc_mod18_session() === $may && adult_mod_ok(current_user()) === $may, "[$engine] $nm: 18+-Moderation " . ($may ? 'ja' : 'nein') . ' (= adult_mod_ok)');
    $h = $view('nx_comm');
    if ($may) t(str_contains($h, 'GRUND ' . $S18) && str_contains($h, $AU) && str_contains($h, $m18) && !str_contains($h, $HINT) && $kpi($h, 'Offene Meldungen') === 2 && $kpi($h, 'Bilder zur Freigabe') === 2 && $kpi($h, 'Beiträge') === 2, "$nm: Moderation zeigt alles");
    else t(!$leak($h) && !str_contains($h, 'NSFW-Bilder') && str_contains($h, 'GRUND ' . $SFW) && str_contains($h, $mSfw) && substr_count($h, $HINT) === 1 && $kpi($h, 'Offene Meldungen') === 1 && $kpi($h, 'Bilder zur Freigabe') === 1 && $kpi($h, 'Beiträge') === 1
        && !str_contains($h, '#' . $mix . ' '), "$nm: nur SFW, Zähler ohne 18+, neutraler Hinweis ohne Anzahl");
    $c = $view('nx_cadm'); $cf = $view('nx_cadm', ['rating' => 'nsfw', 'q' => $S18, 'profile' => 'Name' . $S18]);
    if ($may) t(str_contains($c, $S18 . ' Text') && str_contains($c, $S18 . ' Welt') && $kpi($c, 'Weltbeschr.') === 1 && $kpi($c, 'Beiträge') === 2 && str_contains($cf, $S18 . ' Text'), "$nm: Verwaltung zeigt alles");
    else t(!$leak($c) && !str_contains($c, '🔞 Weltbe') && $kpi($c, 'Weltbeschr.') === -1 && $kpi($c, 'Ghost18Profile') === -1 && $kpi($c, 'Beiträge') === 1 && $kpi($c, 'Aktiv (30 T.)') === 1 && str_contains($c, $SFW . ' Text') && !str_contains($cf, $S18 . ' Text')
        && !str_contains($cf, 'badge red'), "$nm: Verwaltung, Suche, Zähler und Aktivste ohne 18+");
    $w = $view('nx_warn');
    t(str_contains($w, $S18) === $may && str_contains($w, $SFW), "$nm: Protokoll der Warnliste " . ($may ? 'vollständig' : 'ohne 18+-Zeilen'));
}
set_setting('discord_nsfw_off', '');
t(!str_contains(json_encode(nw_admin('usr_x', 'admin_list', ['m18' => 1, '_mod18' => true])), $S18), 'Warnlisten-Verwaltung der App: Protokoll ohne 18+-Zeilen (Person nicht feststellbar), kein Weg über Parameter');

// ---------- 2. Webseite (nexusweb): gleiches Format, gleiche Regel ----------
$as('norm'); $q = nxweb_action($U['norm'], 'nw_mod_queue', []);
t(!$leak(json_encode($q)) && count($q['reports']) === 1 && count($q['media']) === 1 && count($q['pending']) === 1 && !str_contains(json_encode($q, JSON_UNESCAPED_UNICODE), 'Weitere Eintr'), 'Nexus Web, normale Moderation: ohne 18+, kein Hinweis');
$keysN = array_keys($q); $repN = array_keys($q['reports'][0]);
$as('mod18'); $q = nxweb_action($U['mod18'], 'nw_mod_queue', []);
t($leak(json_encode($q)) && count($q['reports']) === 2 && (int)$q['reports'][0]['prio'] === 1 && (int)$q['reports'][0]['post_id'] === $p18 && count($q['pending']) === 3, 'Nexus Web, 18+-Moderator: alles, dringende Meldung zuerst');
t(array_keys($q) === $keysN && array_keys($q['reports'][0]) === $repN && $keysN === ['reports', 'pending', 'media', 'sanctions', 'log'], 'Antwortformat unverändert (gleiche Felder)');
t(nxweb_who($U['norm'])['_mod18'] === false, 'fremde Sitzung (API ohne Anmeldung dieser Person) → nie 18+-Moderation');

// ---------- 3. Bilder ----------
$img = fn(array $who, string $id) => msg(fn() => nc_media_get($who, $id));
$as('norm'); $W = nxweb_who($U['norm']);
t($W['_mod'] && $W['_nsfw'] && str_contains($img($W, $m18), 'Bild nicht gefunden') && $img($W, $m18) === $img($W, str_repeat('a', 24)), 'wartendes 18+-Bild: normale Moderation (NSFW an) bekommt „nicht gefunden“');
t($img($W, $mSfw) === '', 'wartendes SFW-Bild bleibt sichtbar');
$as('mod18'); t($img(nxweb_who($U['mod18']), $m18) === '', '18+-Moderator sieht das wartende 18+-Bild');

// ---------- 4. Aktionen ----------
$gone = 999999;
foreach (['norm', 'mod0', 'root0'] as $k) {
    $as($k);
    $same = true;
    foreach (['hide', 'unhide', 'approve', 'nsfw', 'delete', 'mute', 'ban'] as $do) {
        $a = msg(fn() => admin_nexus_post('nx_comm', ['do' => $do, 'id' => $p18, 'hours' => 1])); $b = msg(fn() => admin_nexus_post('nx_comm', ['do' => $do, 'id' => $gone, 'hours' => 1]));
        if ($a === '' || $a !== $b) { $same = false; echo "     $k/$do: „{$a}“ / „{$b}“\n"; }
    }
    t($same && $st($p18) === 'visible' && $rst($r18a) === 'open' && (int)nc_sanction($AU)['banned'] === 0, "$k: Aktionen auf 18+-Beitrag wie „nicht gefunden“, nichts geändert");
    $same = true;
    foreach (['hide', 'unhide', 'delete', 'nsfw', 'sfw'] as $do) { $a = msg(fn() => admin_nexus_post('nx_cadm', ['do' => $do, 'id' => $p18])); if ($a === '' || $a !== msg(fn() => admin_nexus_post('nx_cadm', ['do' => $do, 'id' => $gone]))) $same = false; }
    t($same && $col('SELECT rating FROM comm_posts WHERE id = ?', [$p18]) === 'nsfw', "$k: Verwaltung ebenso (auch „zurück zu SFW“)");
    $a = msg(fn() => admin_nexus_post('nx_comm', ['do' => 'resolve', 'report' => $r18a]));
    t($a !== '' && $a === msg(fn() => admin_nexus_post('nx_comm', ['do' => 'resolve', 'report' => $gone])) && $rst($r18a) === 'open', "$k: 18+-Meldung nicht erledigbar");
    foreach (['media_ok', 'media_reject'] as $do) { $a = msg(fn() => admin_nexus_post('nx_comm', ['do' => $do, 'media' => $m18])); t($a !== '' && $a === msg(fn() => admin_nexus_post('nx_comm', ['do' => $do, 'media' => str_repeat('b', 24)])) && $mst($m18) === 'pending' && is_file(nc_dir() . '/' . $m18 . '.bin'), "$k: $do auf 18+-Bild wirkt nicht"); }
    $a = msg(fn() => admin_nexus_post('nx_cadm', ['do' => 'wnote_del', 'world' => 'wrld_' . substr($AU, 4), 'vrc_id' => $AU]));
    t($a !== '' && $a === msg(fn() => admin_nexus_post('nx_cadm', ['do' => 'wnote_del', 'world' => 'wrld_' . substr($AU, 4), 'vrc_id' => $AUS])) && (int)$col('SELECT COUNT(*) FROM comm_world_notes') === 1, "$k: Weltbeschreibung bleibt");
    t(str_contains(msg(fn() => admin_nexus_post('nx_cadm', ['do' => 'profile_reset', 'vrc_id' => $AU, 'parts' => ['nsfw']])), 'auswählen'), "$k: 18+-Profilteil nicht zurücksetzbar");
}
$as('norm');
t(str_contains(msg(fn() => nc_delete(nxweb_who($U['norm']), $p18)), 'Nur eigene') && str_contains(msg(fn() => nc_thread(nxweb_who($U['norm']), $w18)), 'nicht verfügbar') && $st($p18) === 'visible', 'direkt über nw_delete/nw_thread: 18+ weder löschbar noch (wartend) lesbar');
$up = nc_upload(nxweb_who($U['norm']), ['data' => base64_encode($gif), 'rating' => 'nsfw']);
t($up['status'] === 'pending', 'eigenes 18+-Bild einer normalen Moderation wird geprüft (keine Selbst-Freigabe)');
// SFW-Moderation geht weiter
$x = $post('sfw'); $xr = $report($x, 'normal'); $xp = $report($x, 'dringend', 1);
t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'nsfw', 'id' => $x])) === '' && $col('SELECT rating FROM comm_posts WHERE id = ?', [$x]) === 'nsfw', 'Umstufen eines SFW-Beitrags bleibt für normale Moderation möglich');
t($rst($xr) === 'open' && $rst($xp) === 'open', '… alle Meldungen bleiben offen für berechtigte Personen, nicht nur die dringende');
t(str_contains(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'hide', 'id' => $x])), 'nicht gefunden'), '… danach wirkt die normale Moderation nicht mehr darauf');
$as('mod18'); $q = nxweb_action($U['mod18'], 'nw_mod_queue', []);
t(in_array($xp, array_map(fn($r) => (int)$r['id'], $q['reports']), true), '… und der 18+-Moderator sieht sie');
$as('norm');
t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'approve', 'id' => $wS])) === '' && $st($wS) === 'visible' && msg(fn() => admin_nexus_post('nx_comm', ['do' => 'media_ok', 'media' => $mSfw])) === '' && $mst($mSfw) === 'ok'
    && msg(fn() => admin_nexus_post('nx_comm', ['do' => 'resolve', 'report' => $rS])) === '' && $rst($rS) === 'done', 'SFW freigeben, Bild freigeben, Meldung erledigen geht weiter');
t(str_contains(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'approve', 'id' => $mix])), 'nicht gefunden') && $st($mix) === 'pending', 'SFW-Beitrag mit 18+-Bild zählt als 18+-Eintrag');
$neu = fn() => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Nexus-Community%' AND detail LIKE '%nsfw%'")->fetchColumn();
t($neu() === 0, 'altes Admin-Protokoll nennt keine 18+-Einträge');
// Berechtigte
$as('mod18');
t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'mute', 'vrc_id' => $AU, 'report' => $r18a, 'hours' => 2, 'note' => 'NOTIZ' . $S18])) === '' && (int)nc_sanction($AU)['mute_until'] > time(), '18+-Moderator: stummschalten aus der Meldung');
$as('norm'); $q = nxweb_action($U['norm'], 'nw_mod_queue', []);
t(count($q['sanctions']) === 1 && !str_contains(json_encode($q), 'NOTIZ'), '… Sperre bleibt für alle sichtbar, die Notiz zum 18+-Eintrag nicht');
$as('mod18');
t(str_contains(json_encode(nxweb_action($U['mod18'], 'nw_mod_queue', [])['log']), 'NOTIZ'), '… 18+-Moderator sieht die Notiz im Protokoll');
t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'media_ok', 'media' => $m18])) === '' && $mst($m18) === 'ok' && $st($w18) === 'visible', '18+-Moderator: Bild freigeben → Beitrag erscheint');
t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'hide', 'id' => $p18])) === '' && $st($p18) === 'hidden' && $rst($r18a) === 'done', '18+-Moderator: ausblenden schließt die Meldung');
t(msg(fn() => admin_nexus_post('nx_cadm', ['do' => 'wnote_del', 'world' => 'wrld_' . substr($AU, 4), 'vrc_id' => $AU])) === '' && (int)$col('SELECT COUNT(*) FROM comm_world_notes') === 0, '18+-Moderator: Weltbeschreibung entfernen');
foreach (['own', 'root'] as $k) { $as($k); $y = $post('nsfw'); t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'delete', 'id' => $y])) === '' && $st($y) === 'deleted', "$k: löschen geht"); }
$as('own', 1); $y = $post('nsfw'); t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'hide', 'id' => $y])) !== '' && $st($y) === 'visible', 'Ansicht als Rolle: Aktion wirkt nicht');
set_setting('discord_nsfw_off', '1'); $as('mod18'); t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'hide', 'id' => $y])) !== '' && $st($y) === 'visible', 'Not-Aus: 18+-Moderator wirkt nicht');
$as('own'); t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'hide', 'id' => $y])) === '' && $st($y) === 'hidden', 'Not-Aus: Besitzerin wirkt'); set_setting('discord_nsfw_off', '');

// ---------- 4b. Gemischte Beiträge: Antworten und Bilder ----------
$as('norm'); $W = nxweb_who($U['norm']); $X = $W; $X['_nsfw'] = false; $X['_mod'] = false; $X['_mod18'] = false;   // $X = Person ohne 18+ und ohne Moderation
$reply = function (int $parent, string $rating, array $media = []) use ($v, $post): int { $i = $post($rating, 'visible', $media); $v->prepare('UPDATE comm_posts SET parent = ? WHERE id = ?')->execute([$parent, $i]); return $i; };
$tp = $post('sfw'); $ra = $reply($tp, 'sfw'); $mr = $media('sfw', 'ok'); $rb = $reply($tp, 'sfw', [$mr]);
t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'nsfw', 'id' => $rb])) === '' && $col('SELECT rating FROM comm_media WHERE id = ?', [$mr]) === 'nsfw', 'nur eine Antwort umgestuft: Antwort und ihr Bild sind 18+');
$th = nc_thread($X, $tp);
t(array_column($th['replies'], 'id') === [$ra] && $th['post']['replies'] === 1 && str_contains($img($X, $mr), 'NSFW'), '… und fehlt im SFW-Beitrag samt Zähler für alle ohne 18+-Freigabe');
t(count(nc_thread(['_nsfw' => true] + $X, $tp)['replies']) === 2, '… mit 18+-Freigabe sichtbar');
$tq = $post('sfw'); $mq = $media('sfw', 'ok'); $rq1 = $reply($tq, 'sfw', [$mq]);
t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'nsfw', 'id' => $tq])) === '' && $col('SELECT rating FROM comm_media WHERE id = ?', [$mq]) === 'nsfw' && $col('SELECT rating FROM comm_posts WHERE id = ?', [$rq1]) === 'nsfw', 'ganzer Beitrag umgestuft: auch die Bilder der Antworten sind 18+');
$as('mod18'); t(msg(fn() => admin_nexus_post('nx_cadm', ['do' => 'sfw', 'id' => $tq])) === '' && nc_thread($X, $tq)['replies'] === [], 'Beitrag zurück zu SFW: 18+-Antworten bleiben für alle ohne Freigabe verborgen');
$ph = $post('sfw'); $phr = $reply($ph, 'nsfw'); $v->prepare("UPDATE comm_posts SET status = 'deleted', author = '', text = '' WHERE id = ?")->execute([$ph]);   // Platzhalter eines gelöschten Kontos
$inFeed = fn(array $w) => in_array($ph, array_map('intval', array_column(nc_feed($w, 'sfw')['posts'] ?? nc_feed($w, 'sfw'), 'id')), true);
t(!$inFeed($X) && nc_thread($X, $ph)['replies'] === [] && $inFeed(['_nsfw' => true] + $X), 'Platzhalter mit nur 18+-Antworten erscheint ohne 18+-Freigabe weder im Feed noch mit Antworten');
$mx = $post('sfw', 'visible', [$media('nsfw', 'ok')]); $mxr = $report($mx, 'GEMISCHT' . $tag);
$as('mod18'); t(msg(fn() => admin_nexus_post('nx_comm', ['do' => 'delete', 'id' => $mx])) === '' && $st($mx) === 'deleted' && $rst($mxr) === 'done', '18+-Moderator: löschen schließt die offene Meldung');
$mx2 = $post('sfw', 'visible', [$media('nsfw', 'ok')]); $report($mx2, 'GEMISCHT' . $tag); $v->prepare('UPDATE comm_posts SET author = ? WHERE id = ?')->execute([$X['vrc_id'], $mx2]); nc_delete($X, $mx2);
$as('norm'); $q = json_encode(nxweb_action($U['norm'], 'nw_mod_queue', []));
t(!str_contains($q, 'GEMISCHT') && !str_contains($q, '#' . $mx . '"'), 'gelöschter Beitrag mit 18+-Bild bleibt 18+ (Meldung und Protokoll nicht für normale Moderation)');
$as('mod18'); t(str_contains(json_encode(nxweb_action($U['mod18'], 'nw_mod_queue', [])), 'GEMISCHT'), '… selbst gelöscht: die Meldung bleibt für berechtigte Personen offen');
$ow = $post('nsfw'); $v->prepare('UPDATE comm_posts SET author = ? WHERE id = ?')->execute([$W['vrc_id'], $ow]); $owr = $report($ow, 'GRUND');
$as('norm'); t(msg(fn() => nxweb_action($U['norm'], 'nw_mod', ['do' => 'delete', 'data' => json_encode(['id' => $ow])])) === '' && $rst($owr) === 'open', 'eigenen gemeldeten 18+-Beitrag über die Moderation löschen: die Meldung bleibt offen');

// ---------- 5. Chaträume und Auto-Moderation ----------
rm_seed(); $rid = (int)$col("SELECT id FROM comm_rooms WHERE space_id = 0 AND enc = 0 AND archived = 0 AND legacy = 0 ORDER BY id LIMIT 1");
t($rid > 0, 'öffentlicher Chatraum vorhanden');
$c18 = $post('nsfw', 'hidden', [], $rid); $cS = $post('sfw', 'hidden', [], $rid); $report($c18, 'GRUND ' . $S18, 1); $report($cS, 'GRUND ' . $SFW);
$as('norm'); $W = nxweb_who($U['norm']); $rq = rm_mod($W, $rid, 'queue', []);
t(count($rq['held']) === 1 && count($rq['reports']) === 1 && !$leak(json_encode($rq)) && array_keys($rq['reports'][0]) === ['id', 'post_id', 'reason', 'created', 'prio', 'author', 'text'], 'Raum-Moderation ohne 18+-Einträge, Format unverändert');
$same = true; foreach (['delete', 'approve', 'hide', 'pin'] as $do) { $a = msg(fn() => rm_mod($W, $rid, $do, ['id' => $c18])); if ($a === '' || $a !== msg(fn() => rm_mod($W, $rid, $do, ['id' => $gone]))) $same = false; }
t($same && $st($c18) === 'hidden', 'Raum-Aktionen auf 18+ wie „nicht da“');
$as('mod18'); $rq = rm_mod(nxweb_who($U['mod18']), $rid, 'queue', []);
t(count($rq['held']) === 2 && count($rq['reports']) === 2 && (int)$rq['reports'][0]['prio'] === 1, 'Raum-Moderation: 18+-Moderator sieht alles, dringend zuerst');
$ver = ['action' => 'hide', 'reasons' => ['reports'], 'detail' => 'Meldeschwelle'];
$a18 = am_enqueue(0, 'room_msg', $c18, $U['aut'], $ver, $S18 . ' Auszug'); $aS = am_enqueue(0, 'room_msg', $cS, $U['aut'], $ver, $SFW . ' Auszug');
foreach ([['norm', 0, false], ['mod0', 0, false], ['mod18', 0, true], ['mod18', $r18, false], ['own', 0, true]] as [$k, $pv, $may]) {
    $as($k, $pv); $h = $amview(); $nav = admin_open_items(['automod' => 1])['automod'][2] ?? 0;
    t(str_contains($h, $S18) === $may && str_contains($h, $SFW) && str_contains($h, $HINT) === !$may && am_counts(0, current_user())['open'] === ($may ? 2 : 1) && $nav === ($may ? 2 : 1), "Auto-Moderation, $k" . ($pv ? ' (Vorschau)' : '') . ': ' . ($may ? 'alles' : 'ohne 18+, Zähler ohne 18+, neutraler Hinweis'));
}
t(am_counts(0)['open'] === 1, 'Zähler ohne Person → ohne 18+');
$as('norm'); $a = msg(fn() => admin_am_post('amq_decide', ['id' => $a18, 'decision' => 'approve']));
t($a !== '' && $a === msg(fn() => admin_am_post('amq_decide', ['id' => $gone, 'decision' => 'approve'])) && $st($c18) === 'hidden', 'Auto-Moderation: Entscheidung über 18+ wie „nicht gefunden“');
$as('mod18'); t(msg(fn() => admin_am_post('amq_decide', ['id' => $a18, 'decision' => 'approve'])) === '' && $st($c18) === 'visible', '18+-Moderator entscheidet');

// ---------- 6. 18+-Vorlagen (Prüfliste, Meldungen) ----------
$as('norm'); $W = nxweb_who($U['norm']);
t(str_contains(msg(fn() => cl_action($W, 'tpl_reports', [])), '18+-Moderator') && str_contains(msg(fn() => cl_action($W, 'tpl_queue', [])), '18+-Moderator'), 'Vorlagen: Prüflisten nicht für normale Moderation');
$as('mod18'); t(msg(fn() => cl_action(nxweb_who($U['mod18']), 'tpl_reports', [])) === '' && msg(fn() => cl_action(nxweb_who($U['mod18']), 'tpl_queue', [])) === '', 'Vorlagen: 18+-Moderator darf');

// ---------- 7. App-Weg (nexuscomm.php mit Konto-Token + Schlüssel „mod“) und Bild-Vorschau der Zentrale, über HTTP ----------
$aP = $post('nsfw'); $aR = $report($aP, 'GRUND ' . $S18, 1); $aM = $media('nsfw'); $bP = $post('sfw'); $bR = $report($bP, 'GRUND ' . $SFW); $bM = $media('sfw');
$tok = []; foreach (['norm', 'mod18', 'mod0', 'own', 'root'] as $k) $tok[$k] = nx_device_token($vid($k), 'Test', $U[$k]);
$tok['alt'] = nx_device_token($vid('mod18'), 'Altes Gerät', 0);
unset($_SESSION['auth']); current_user(true);
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . '); $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' $f = ltrim($u, "/"); if (!in_array($f, ["nexuscomm.php", "admin.php", "nexuswarn.php"], true)) { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3', 'NEXUS_WARN_TEST_PUBKEY' => (string)getenv('NEXUS_WARN_TEST_PUBKEY')]);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$req = function (string $path, ?array $json = null, string $jar = '') use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    if ($json !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($json)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $b = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); return [$c, $b];
};
$app = fn(string $k, string $a, array $in = []) => $req('/nexuscomm.php?a=' . $a, $in + ['token' => $GLOBALS['tok'][$k], 'key' => mod_key($vid($k === 'alt' ? 'mod18' : $k))]);
try {
    foreach (['norm' => false, 'mod0' => false, 'alt' => false, 'mod18' => true, 'root' => true, 'own' => true] as $k => $may) {
        [$c, $b] = $app($k, 'mod_queue'); $j = json_decode($b, true) ?: [];
        t($c === 200 && array_keys($j) === $keysN && str_contains($b, $SFW) && str_contains($b, $bM) && str_contains($b, $aM) === $may && in_array($aR, array_map(fn($r) => (int)$r['id'], $j['reports'] ?? []), true) === $may && (str_contains($b, $S18) === $may),
            "App, $k" . ($k === 'alt' ? ' (Gerät ohne GhostID-Verknüpfung)' : '') . ': ' . ($may ? 'mit' : 'ohne') . ' 18+, gleiches Format');
    }
    foreach (['norm', 'alt'] as $k) {
        t($app($k, 'mod', ['do' => 'hide', 'id' => $aP]) === $app($k, 'mod', ['do' => 'hide', 'id' => $gone]) && $app($k, 'mod', ['do' => 'media_ok', 'media' => $aM]) === $app($k, 'mod', ['do' => 'media_ok', 'media' => str_repeat('c', 24)])
            && $app($k, 'mod', ['do' => 'resolve', 'report' => $aR]) === $app($k, 'mod', ['do' => 'resolve', 'report' => $gone]) && $app($k, 'mod', ['do' => 'ban', 'id' => $aP])[0] === 400 && $app($k, 'delete', ['id' => $aP]) === $app($k, 'delete', ['id' => $gone])
            && $st($aP) === 'visible' && $mst($aM) === 'pending' && $rst($aR) === 'open', "App, $k: Aktionen auf 18+ wie „nicht gefunden“");
        t($app($k, 'media', ['id' => $aM])[0] === 400 && $app($k, 'mod_queue', ['_mod18' => true, '_nsfw' => true])[1] === $app($k, 'mod_queue')[1], "App, $k: 18+-Bild nicht abrufbar, Parameter schalten nichts frei");
    }
    set_setting('discord_nsfw_off', '1'); [$c, $b] = $app('mod18', 'mod_queue'); t($c === 200 && !str_contains($b, $S18), 'App, Not-Aus: ohne 18+'); set_setting('discord_nsfw_off', '');
    $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$U['mod18']]); t(!str_contains($app('mod18', 'mod_queue')[1], $S18), 'App, GhostID gesperrt: ohne 18+'); $db->prepare('UPDATE users SET active = 1 WHERE id = ?')->execute([$U['mod18']]);
    $tok['mod18'] = nx_device_token($vid('mod18'), 'Test', $U['mod18']);
    [$c, $b] = $app('mod18', 'media', ['id' => $aM]); t($c === 200 && $b === $gif, 'App, 18+-Moderator: Bild zur Prüfung');
    t($app('mod18', 'mod', ['do' => 'hide', 'id' => $aP])[0] === 200 && $st($aP) === 'hidden' && $rst($aR) === 'done', 'App, 18+-Moderator: Aktion wirkt');
    foreach (['norm' => false, 'mod0' => false, 'mod18' => true, 'own' => true, 'root' => true] as $k => $may) {
        $jar = $tmp . '/jar_' . $k; $req('/__testlogin/' . $U[$k], null, $jar);
        [$c, $b] = $req('/admin.php?tab=nx_comm&nx_img=' . $aM, null, $jar); [$c2, $b2] = $req('/admin.php?tab=nx_comm&nx_img=' . $bM, null, $jar);
        t(($may ? $c === 200 && $b === $gif : $c === 404 && $b === '') && $c2 === 200 && $b2 === $gif, "Zentrale, Bild-Vorschau $k: 18+ " . ($may ? 'ja' : '404') . ', SFW ja (' . $c . '/' . $c2 . ')');
    }
    [$c, $b] = $req('/admin.php?tab=nx_comm', null, $tmp . '/jar_norm'); t($c === 200 && !str_contains($b, $S18) && !str_contains($b, $aM) && str_contains($b, $HINT), 'Zentrale, ganze Seite: normale Moderation ohne 18+, mit Hinweis');
    [$c, $b] = $req('/nexuswarn.php', null, $tmp . '/jar_norm'); t($c === 200 && !str_contains($b, $S18), 'nexuswarn.php: Protokoll ohne 18+-Zeilen');
} finally { proc_terminate($proc); proc_close($proc); }

// ---------- 8. Wächter: „_nsfw“/„_mod18“ nur aus den geprüften Quellen (Positivliste, alle PHP-Dateien der Webseite außer Tests) ----------
/** Verstöße im Quelltext: jede Zuweisung (Kommentare entfernt, über Zeilen hinweg) muss auf der Liste stehen; „$m18“ nur aus nc_mod18…() */
$guard = function (string $src): array {
    $code = ''; foreach (token_get_all($src) as $x) $code .= is_array($x) ? (in_array($x[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : ($x[0] === T_WHITESPACE ? ' ' : $x[1])) : $x;
    $ok = '(?:false|\$m18|\$mod && nc_mod18_app\(\$a\)|\$a\[\'_mod\'\] && nc_mod18_session\(\$uid\)|nx_nsfw_allowed\(\$a\)(?: && !az18_blocked\(\$uid\))?)\s*[,;\]]';
    $bad = [];
    if (preg_match_all('/[\'"]_(?:nsfw|mod18)[\'"]\s*(?:=>|\]\s*(?:[|&?.^]{0,2}=)(?![=>]))\s*+(?!' . $ok . ')[^\n]{0,60}/', $code, $m)) $bad = $m[0];
    if (preg_match_all('/\$m18\s*(?:[|&?.^]{0,2}=)(?![=>])\s*+(?!nc_mod18(?:_session\(\)|\(\$who\));|false\))[^\n]{0,60}/', $code, $m)) $bad = array_merge($bad, $m[0]);
    if (preg_match_all('/\bnw_admin_data\(\s*+(?!\)|nc_mod18_session\(\)\)|bool \$m18)[^\n]{0,40}/', $code, $m)) $bad = array_merge($bad, $m[0]);
    return $bad;
};
$hits = []; $scan = glob($root . '/*.php') ?: [];
foreach (['inc', 'widgets', 'tools'] as $d) foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $d, FilesystemIterator::SKIP_DOTS)) as $f) if ($f->getExtension() === 'php' && !str_contains(str_replace('\\', '/', (string)$f), '/tools/tests/')) $scan[] = (string)$f;
$found = 0;
foreach ($scan as $f) { $src = (string)file_get_contents($f); if (!preg_match('/_nsfw|_mod18|\$m18|nw_admin_data/', $src)) continue; $found++; foreach ($guard($src) as $b) $hits[] = substr($f, strlen($root) + 1) . ': ' . $b; }
t(count($scan) > 100 && $found >= 8 && !$hits, 'Wächter: „_nsfw/_mod18“ nur aus geprüften Quellen' . ($hits ? ' – ' . implode(' | ', $hits) : ''));
$miss = [];
foreach (["\$w = ['vrc_id' => 'web', '_nsfw' => true];", '$a["_nsfw"] = true;', "\$w = ['_mod18' =>\n 1];", "\$w = ['_mod18' => /* x */ TRUE];", "\$w = ['_mod18' => !empty(\$in['x'])];", "\$a['_mod18'] = \$a['_mod'];", "\$a['_mod18'] ??= true;",
    '$m18 = true;', '$m18 = nc_mod18_session() || $x;', "\$w = ['_mod18' => \$m18 || true];", 'nw_admin_data(true);'] as $c) if (!$guard('<?php ' . $c)) $miss[] = $c;
t(!$miss && !$guard("<?php \$m18 = nc_mod18_session(); \$w = ['_nsfw' => \$m18, '_mod18' => \$m18]; if (\$a['_mod18'] === true || \$m18 == 1) \$a['_nsfw'] = false;"), 'Wächter erkennt Umgehungen und lässt die richtigen Schreibweisen durch' . ($miss ? ' – ' . implode(' | ', $miss) : ''));

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
if ($fails && is_file($tmp . '/srv.log')) echo implode('', array_slice(preg_grep('/PHP|error/i', file($tmp . '/srv.log')) ?: [], -10));
rmrf($tmp);
exit($fails ? 1 : 0);
