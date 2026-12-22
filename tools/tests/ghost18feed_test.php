<?php
require_once __DIR__ . '/_2fa.php';
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: 🔞 interne Ansicht, Oberfläche (g18.php?s=beitraege, inc/modules/ghost18feed.php): Tore (Seite, Bilder, Blättermarken), Einwilligung,
 * Hinweis, Freigaben, Schalter, Texte, Export, Kopfzeilen und echte HTTP-Aufrufe (php -S). Nur Attrappen und rein technische Testdaten.
 *   php tools/tests/ghost18feed_test.php                    (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ghost18feed_test.php    (Test-MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gng18f-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.61'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18.php';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/ghost18.php';
require_once $root . '/inc/modules/strip.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/adult94.php';
require_once $root . '/inc/modules/gwfeed.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db(); acc_schema(); gwf_schema(); strip_schema(); $cdb = nc_db();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('adult_stage', ''); set_setting('darkroom_sperre', ''); set_setting('nsfw_cfg', '{}');
set_setting(STRIP_ON_SETTING, '1'); set_setting(GWF_ON_SETTING, '');
if (db_is_mysql()) {   // gleiche Testdatenbank: frühere Läufe zählen nicht
    foreach (['gwf_share', 'gwf_share_log', 'gwf_hidden', 'gwf_reports', 'strip_optin', 'g18_optin', 'g18_consent'] as $tb) $db->exec('DELETE FROM ' . $tb);
    foreach (['comm_posts', 'comm_media', 'chat_blocks', 'comm_sanctions'] as $tb) $cdb->exec('DELETE FROM ' . $tb);
}

// ---------- Darkroom- und GhostStrip-Attrappe ----------
$drc = $tmp . '/darkroom-tor.env';
file_put_contents($drc, "DR_HOST='darkroom.site.test'\nDR_SITE='https://site.test'\nDR_KEY='" . str_repeat('Ab3', 22) . "'\n"); chmod($drc, 0640);
putenv('GN_DARKROOM_CONF=' . $drc); dr_conf(true);
$sc = $tmp . '/strip.env'; file_put_contents($sc, "STRIP_WEB_KEY='" . str_repeat('Wk7', 22) . "'\nSTRIP_BOT_KEY='" . str_repeat('Bk9', 24) . "'\n"); chmod($sc, 0640);
putenv('GN_STRIP_CONF=' . $sc); strip_conf(true);
$SD = $tmp . '/strip'; mkdir($SD . '/m', 0750, true); putenv('GN_STRIP_DIR=' . $SD);

// ---------- Konten ----------
$PW = 'Test-Passwort-123!';
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['GwT' . bin2hex(random_bytes(4))]); $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$owner = roles_owner_id();
if ($owner <= 0) { auth_create('gwfown' . $tag, $PW, 1, 'Besitzerin'); $owner = roles_owner_id(); }
$base = ['darkroom.access', 'nsfw.browse', 'media.browse', 'community.use'];
$R = $mkrole(array_merge(['ghost18.use'], $base)); $RnoG = $mkrole($base); $RnoD = $mkrole(['ghost18.use', 'community.use']);
$vidOf = fn(int $uid) => 'usr_' . substr(md5($uid . $tag), 0, 8) . '-1111-2222-3333-444444444444';
$mkv = function (int $uid, bool $on = true) use ($vidOf) {
    $va = $vidOf($uid);
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $va, 'VR' . $uid, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$va]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, ?, 0)")
        ->execute([$va, 'Anzeige ' . $uid, time(), time(), time(), time() + 86400, $on ? 1 : 0]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$va]);
    return $va;
};
$mk = function (string $k, int $role) use ($tag, $PW, $mkv): int {
    $id = auth_create('gwf' . $k . $tag, $PW, $role, ucfirst($k));
    $mkv($id); test_2fa_account($id);
    set_setting('nsfw_age_' . $id, date('c')); set_setting('media_mode_' . $id, 'nsfw');
    return $id;
};
$A = $mk('a', $R);        // betrachtet, alle Tore offen
$B = $mk('b', $R);        // veröffentlicht in beiden Quellen
$C = $mk('c', $R);        // zweite Urheber:in
$NG = $mk('ng', $RnoG);   // ohne ghost18.use
$ND = $mk('nd', $RnoD);   // ohne Darkroom-Recht → nur comm
$SU = $mk('su', $RnoG);   // RootAdmin
// GhostStrip verlangt das Recht darkroom.access auch von der Besitzerin, wenn ihre Rolle es nicht mitbringt (bestehendes Tor)
$db->prepare('INSERT INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$owner, $mkrole(['darkroom.access'])]);
$mkv($owner); test_2fa_account($owner); set_setting('nsfw_age_' . $owner, date('c')); set_setting('media_mode_' . $owner, 'nsfw');
file_put_contents(SV_SUPERUSERS_FILE, "# Test\ngwfsu$tag\n");
$as = function (int $uid): array { unset($_SESSION['auth'], $_SESSION['az18']); test_2fa_session($uid); current_user(true); return user_load($uid); };
$consent = function (int $uid, bool $on = true) use ($db) {
    $db->prepare('DELETE FROM g18_consent WHERE user_id = ? AND feature = ?')->execute([$uid, GWF_SECTION]);
    if ($on) $db->prepare('INSERT INTO g18_consent (user_id, feature, device, at) VALUES (?, ?, ?, ?)')->execute([$uid, GWF_SECTION, G18_DEVICE_WEB, time()]);
};
$enter = function (int $uid) use ($as, $consent) { g18_optin_set($as($uid), true, true); $consent($uid); };

// ---------- Testbeiträge ----------
$now = time(); $vB = $vidOf($B); $vC = $vidOf($C);
$gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
$media = function (string $owner, string $status = 'ok') use ($cdb, $gif): string {
    $id = bin2hex(random_bytes(12)); file_put_contents(nc_dir() . '/' . $id . '.bin', $gif);
    $cdb->prepare("INSERT INTO comm_media (id, owner, mime, size, rating, status, created) VALUES (?, ?, 'image/gif', ?, 'nsfw', ?, ?)")->execute([$id, $owner, strlen($gif), $status, time()]);
    return $id;
};
$post = function (string $author, string $text, int $at, array $m = [], string $rating = 'nsfw', string $status = 'visible', int $parent = 0, int $room = 0) use ($cdb): string {
    $cdb->prepare("INSERT INTO comm_posts (author, rating, text, media, parent, created, edited, status, mod_note, room_id, mentions) VALUES (?, ?, ?, ?, ?, ?, 0, ?, '', ?, '')")
        ->execute([$author, $rating, $text, json_encode($m), $parent, $at, $status, $room]);
    return (string)$cdb->lastInsertId();
};
$f1 = str_repeat('a', 32) . '.jpg'; file_put_contents("$SD/m/$f1", "\xff\xd8\xff\xe0JFIFtest");
$sid = fn(int $i) => sprintf('%024x', $i);
$sp = fn(int $i, int $uid, int $at, string $cap, string $name = 'Testkonto', string $alt = '') =>
    ['id' => $sid($i), 'sub' => (string)$uid, 'user' => 'testkonto' . $uid, 'name' => $name, 'caption' => $cap, 'at' => $at, 'media' => [['f' => $f1, 'mime' => 'image/jpeg', 'w' => 1, 'h' => 1, 'alt' => $alt]]];
$SP = [];
$ix = function (array $posts) use ($SD) { $f = "$SD/index.json"; file_put_contents($f, json_encode(['v' => 1, 't' => time(), 'posts' => array_values($posts)])); chmod($f, 0640); };
$SP[1] = $sp(1, $B, $now - 100, 'Testbeitrag S1'); $ix($SP);
$m1 = $media($vB); $mPend = $media($vB, 'pending'); $mRej = $media($vB, 'rejected'); $mFremd = $media($vC);
$K1 = $post($vB, 'Testbeitrag K1', $now - 50, [$m1, $mPend, $mRej, $mFremd]);
$keys = fn(array $r) => array_map(fn($i) => $i['src'] . ':' . $i['ref'], $r['items']);


// ---------- Seite (Aufruf wie g18.php) ----------
$page = function (int $uid, string $s = GWF_SECTION, string $c = '') use ($as): string {
    $u = $as($uid);
    return g18_render_shell(['me' => $u, 's' => $s, 'consents' => g18_consent_list($uid), 'c' => $c]);
};
$norm = fn(string $h): string => (string)preg_replace(['/name="_csrf" value="[^"]*"/', '/\?v=\d+/', '/&amp;v=\d+/', '/data-g18v-cfg="[^"]*"/'], '', $h);
$content = fn(string $h): bool => str_contains($h, 'g18f-') || str_contains($h, 'Testbeitrag') || str_contains($h, 'gwm=') || str_contains($h, 'strip.php?m=') || str_contains($h, 's=beitraege');
$noInline = fn(string $h): bool => !preg_match('/<script(?![^>]*\bsrc=)[^>]*>/i', $h) && !preg_match('/<[^>]+\son[a-z]+\s*=/i', $h);
$media404 = fn(int $uid, string $id): bool => g18f_media_response($uid ? $as($uid) : null, $id)[0] === 404 && g18f_media_response($uid ? $as($uid) : null, $id)[2] === '';

// ---------- Schalter aus ----------
foreach ([$A, $B, $C, $SU, $owner] as $x) g18_optin_set($as($x), true, true);
t(!g18f_on() && !in_array(GWF_SECTION, g18_consent_features(), true) && count(g18_consent_features()) === 14, 'Schalter aus (Standard): keine Einwilligung abgefragt');
$page($A);   // erster Aufruf je Prozess bindet die Sprach-Skripte einmalig ein
$x = $page($A); $y = $page($A, 'gibtsnicht');
t($norm($x) === $norm($y) && !$content($x) && !preg_match('/>\s*Beiträge\s*</u', $x), 'Schalter aus: kein Eintrag, direkte Adresse wie ein unbekannter Bereich');
t($media404($A, $m1) && !str_contains($page($A, 'zentrale'), 'g18fsw'), '… kein Bild, kein Schalter für Mitglieder');
t(str_contains($page($owner, 'zentrale'), 'g18fsw') && str_contains($page($SU, 'zentrale'), 'g18fsw'), 'Schalter in der 18+-Zentrale: nur Besitzerin und RootAdmin');
t(g18f_post($as($A), 'g18f_switch', ['on' => '1']) !== '' && !g18f_on(), 'Mitglied kann nicht einschalten');
$uO = $as($owner); test_2fa_off();
g18f_post($uO, 'g18f_switch', ['on' => '1']);
t(!g18f_on(), 'ohne zweiten Faktor kein Einschalten');
t(throws(fn() => g18f_switch(array_merge(user_load($owner), ['preview' => 1]), true)) && !g18f_on(), '„Ansicht als Rolle“ kein Einschalten');
g18f_post($as($SU), 'g18f_switch', ['on' => '1']);
t(g18f_on(), 'RootAdmin schaltet ein');
set_setting(GWF_ON_SETTING, '0'); g18f_post($as($owner), 'g18f_switch', ['on' => '1']);
t(g18f_on(), 'Besitzerin schaltet ein');

// ---------- Einwilligung ----------
$x = $page($A);
t(in_array(GWF_SECTION, g18_consent_features(), true) && str_contains($x, 'consent_beitraege') && !$content(str_replace('g18.php?s=beitraege', '', $x)), 'ohne Einwilligung: Einwilligungs-Seite, keine Beiträge');
t(str_contains($x, 'href="g18.php?s=beitraege"'), 'Eintrag in der Seitenleiste');
g18_consent_set($as($A), 'toys', true);
$x = $page($A);
t(str_contains($x, 'name="act" value="g18_consent"') && str_contains($x, '[[Platzhalter: consent_beitraege'), 'Einzel-Einwilligung mit Platzhalter');
foreach ([$A, $B, $C, $SU, $owner] as $x) g18_consent_set($as($x), GWF_SECTION, true);

// ---------- Ansicht, Bilder erst nach Klick ----------
foreach ([$B, $C] as $x) { g18f_post($as($x), 'g18f_share', ['src' => 'comm', 'ok' => '1']); strip_optin_set($as($x), true); }
$h = $page($A);
t(str_contains($h, 'Testbeitrag K1') && str_contains($h, 'Testbeitrag S1'), 'beide Quellen in der Ansicht');
t(!preg_match('/<img(?! class="gn-pi)/', $h) && !str_contains($h, 'gwm=') && !str_contains($h, 'strip.php?m=') && substr_count($h, '>Bilder zeigen</button>') === 3 && preg_match_all('/id="(g18f-[a-z]+-\w+)-h".*?aria-describedby="\1-h"/s', $h) === 2, 'vor dem Klick keine einzige Bildadresse');
g18f_post($as($A), 'g18f_images', ['on' => '1']);
$h = $page($A);
t(str_contains($h, 'src="g18.php?gwm=' . $m1 . '"') && str_contains($h, 'src="strip.php?m=') && str_contains($h, 'Bilder verbergen') && !str_contains($h, $mPend) && !str_contains($h, $mRej), 'nach dem Klick: nur freigegebene Bilder, mit alt');
t(preg_match('/<img[^>]+alt="Bild 1 zum Beitrag von /', $h) === 1, 'alt-Text ohne Bildbeschreibung: sachlicher Ersatz');
t(!preg_match('/<img(?! class="gn-pi)/', $page($C)), '„Bilder zeigen“ gilt nur für die eigene Sitzung bzw. Person');
g18f_post($as($A), 'g18f_images', ['on' => '0']);
t(!preg_match('/<img(?! class="gn-pi)/', $page($A)), 'wieder verbergen');
g18f_post($as($A), 'g18f_images', ['on' => '1']);
$h = $page($A);
t(str_contains($h, 'class="panel sz-') && substr_count($h, 'class="panel sz-s g18f-post"') + substr_count($h, 'class="panel sz-m g18f-post"') + substr_count($h, 'class="panel sz-l g18f-post"') + substr_count($h, 'class="panel sz-xl g18f-post"') === 2, 'Karten im 4er-Raster');
$w = fn(array $z) => array_sum(array_map(fn($s) => ['sz-s' => 1, 'sz-m' => 2, 'sz-l' => 3, 'sz-xl' => 4][$s], g18f_sizes($z)));
$bad = 0; for ($i = 1; $i <= 24; $i++) for ($j = 0; $j < 3; $j++) { $z = []; for ($k = 0; $k < $i; $k++) $z[] = ['media' => ($k + $j) % 3 ? [1] : []]; if ($w($z) % 4 !== 0) $bad++; }
t($bad === 0, 'Kartenbreiten füllen die Reihen immer auf');
t($noInline($h) && !str_contains($h, 'og:') && str_contains($h, 'data-no-sitenav') && str_contains($h, 'assets/js/g18-feed.js'), 'keine Inline-Skripte, keine OG-Daten');
t(str_contains($h, '[[Platzhalter: beitraege_title') && str_contains($h, '[[Platzhalter: beitraege_intro') && str_contains($h, G18_TEXT_CORE['beitraege_intro']['de'])
    && str_contains($h, G18_TEXT_CORE['beitraege_report_hint']['de']) && str_contains($h, G18_TEXT_CORE['beitraege_optin_hint']['de']), 'Platzhalter und feste Schutzsätze');
t(str_contains($h, '<input type="hidden" name="act" value="g18f_report">') && str_contains($h, 'value="minor"') && str_contains($h, 'value="consent"') && preg_match_all('/<summary aria-describedby="g18f-[a-z]+-\w+-h">Melden<\/summary>/', $h) === 2
    && !preg_match('/Gef(ä|ae)llt mir|Kommentieren|>Teilen</u', $h) && !preg_match('/\d+ Beiträge/', $h), 'Melden an jeder fremden Karte; kein Gefällt-mir, Kommentar, Teilen, Zähler');
t(str_contains($h, 'href="strip.php?p=' . $sid(1) . '"') && str_contains($h, 'href="nexus.php#t=community:feed"'), '„Öffnen“ führt zur Quelle');
$hb = $page($B);
t(substr_count($hb, '>Hier nicht zeigen</button>') === 2 && !str_contains($hb, '>Melden</summary>'), 'eigene Beiträge: ausblenden statt melden');
$xss = $post($vB, 'Testbeitrag <script>x</script> "q"', $now - 2);
t(!str_contains($page($A), '<script>x') && str_contains($page($A), '&lt;script&gt;x'), 'Text maskiert');
$cdb->prepare('DELETE FROM comm_posts WHERE id = ?')->execute([(int)$xss]);

// ---------- Filter ----------
g18f_post($as($A), 'g18f_filter', ['src' => 'comm']);
$h = $page($A);
t(str_contains($h, 'Testbeitrag K1') && !str_contains($h, 'Testbeitrag S1') && preg_match('/value="comm"[^>]*aria-pressed="true"/', $h) === 1, 'Filter je Quelle (per POST)');
g18f_post($as($A), 'g18f_filter', ['src' => 'x']);
$x = $page($ND); g18_optin_set($as($ND), true, true); g18_consent_set($as($ND), GWF_SECTION, true); $x = $page($ND);
t(str_contains($x, 'Testbeitrag K1') && !str_contains($x, 'GhostStrip</button>') && !str_contains($x, 'data-g18f-src="strip"') && !str_contains($x, 'Testbeitrag S1'), 'Quelle mit zuem Tor fehlt ohne Hinweis (auch in Filter und Freigaben)');

// ---------- Freigaben ----------
$h = $page($C);
t(str_contains($h, 'data-g18f-src="comm"') && str_contains($h, 'data-g18f-src="strip"') && substr_count($h, '>Freigabe zurücknehmen</button>') >= 2, 'Meine Freigaben: beide an, je ein Klick zurück');
g18f_post($as($C), 'g18f_revoke', ['src' => 'comm']); g18f_post($as($C), 'g18f_revoke', ['src' => 'strip']);
$h = $page($C);
t(!gwf_share_on($C, 'comm') && !strip_optin_on($C) && str_contains($h, 'name="act" value="g18f_share"') && str_contains($h, 'name="ok" value="1" required') && !str_contains($h, 'checked') && str_contains($h, 'href="strip.php">In GhostStrip freigeben'), 'zurückgenommen; Erteilen mit leerem Haken');
t(str_contains($h, e(gwf_share_text('comm'))) && str_contains(gwf_share_text('comm'), 'Verified 18+') && str_contains(gwf_share_text('comm'), 'unter „Beiträge“') && str_contains(gwf_share_text('comm'), 'im 18+-Bereich der GhostNode-Webseite'), 'Einwilligungstext sagt, wer es sieht und wo');
t(str_contains(gwf_share_text('comm'), 'Anzeigename, Zeitpunkt, Text und Bilder') && str_contains(gwf_share_text('comm'), 'jederzeit zurücknehmen') && isset(g18_dict()['en'][gwf_share_text('comm')]), '… was gezeigt wird und dass Widerruf jederzeit geht (übersetzt)');
g18f_post($as($C), 'g18f_share', ['src' => 'comm']);
t(!gwf_share_on($C, 'comm') && str_contains($page($C), 'Bitte bestätige zuerst'), 'ohne Haken keine Freigabe, mit Meldung');
g18f_post($as($B), 'g18f_hide', ['src' => 'comm', 'ref' => $K1, 'on' => '1']);
$h = $page($B);
t(!str_contains($page($A), 'Testbeitrag K1') && str_contains($h, 'Hier nicht gezeigt') && str_contains($h, '>Wieder zeigen</button>'), 'Hier nicht zeigen, mit Weg zurück');
g18f_post($as($B), 'g18f_hide', ['src' => 'comm', 'ref' => $K1, 'on' => '0']);
t(str_contains($page($A), 'Testbeitrag K1'), 'wieder gezeigt');

// ---------- Hinweis zur bestehenden GhostStrip-Freigabe ----------
$as($B); $hm = strip_optin_form_html($B, 'strip'); $mm = strip_optin_form_html($B);
t(str_contains($hm, 'gs-optin-hint') && str_contains($hm, 'name="act" value="g18f_hint"') && str_contains($mm, 'gs-optin-hint') && str_contains($hm, STRIP_OPTOUT_ACT), 'Hinweis an der Verwaltung der GhostStrip-Freigabe, mit Zurücknehmen direkt darüber');
$h = $page($B);
t(str_contains($h, 'id="g18fh"') && str_contains($h, 'value="g18f_hint"'), 'Hinweis auch in der Ansicht');
set_setting(GWF_ON_SETTING, '0'); $as($B);
t(!str_contains(strip_optin_form_html($B, 'strip'), 'gs-optin-hint'), 'Schalter aus: kein Hinweis');
set_setting(GWF_ON_SETTING, '1');
g18f_post($as($B), 'g18f_hint', []);
$as($B);
t(!str_contains($page($B), 'id="g18fh"'), 'nach „Verstanden“ nicht mehr (Ansicht)');
$as($B); t(!str_contains(strip_optin_form_html($B, 'strip'), 'gs-optin-hint'), '… und nicht mehr an der GhostStrip-Freigabe');
$as($A); t(!str_contains(strip_optin_form_html($A, 'strip'), 'gs-optin-hint'), 'ohne Freigabe nie ein Hinweis');

// vor dem Erteilen steht am Formular, wo die Freigabe noch gilt; ohne eingeschaltete Ansicht nichts davon
$as($A); $x = strip_optin_form_html($A, 'strip'); set_setting(GWF_ON_SETTING, '0'); $y = strip_optin_form_html($A, 'strip'); set_setting(GWF_ON_SETTING, '1');
t(str_contains($x, 'Gilt auch für „Beiträge“') && str_contains($x, 'name="hinweis" value="1"') && !str_contains($y, 'Beiträge“') && !str_contains($y, 'hinweis'), 'GhostStrip-Freigabe: Hinweis schon vor dem Erteilen, nur bei eingeschalteter Ansicht');

// ---------- Blockierungen in GhostStrip selbst (Seite, Übersicht, Bild) ----------
$blk = fn(string $a, string $b) => nx_db()->prepare('INSERT INTO chat_blocks (owner, blocked, created) VALUES (?, ?, ?)')->execute([$a, $b, time()]);
$see = fn(): array => [count(strip_web_posts(['id' => $sid(1)], user_load($A))), count(strip_web_posts(['limit' => 50], user_load($A))), count(strip_gallery_search($as($A), '')['posts'] ?? []), (int)str_contains(medien_strip_html($as($A)), $sid(1))];
$s0 = $see(); $blk($vidOf($A), 'gn_' . $B); $s1 = $see(); nx_db()->exec('DELETE FROM chat_blocks'); $blk($vB, 'gn_' . $A); $s2 = $see();
t($s0 === [1, 1, 1, 1] && $s1 === [0, 0, 0, 0] && $s2 === [0, 0, 0, 0] && count(strip_web_posts(['id' => $sid(1)])) === 1 && count(strip_web_posts(['id' => $sid(1)], user_load($C))) === 1, 'GhostStrip: blockiert (beide Richtungen) → Beitrag und Bild fehlen, für andere nicht');
nx_db()->exec('DELETE FROM chat_blocks');

// ---------- Tore: Seite, Bild, Blättermarke ----------
for ($i = 1; $i <= 30; $i++) $post($vB, 'Testbeitrag P' . $i, $now - 1000 - $i);
$h = $page($A);
t(substr_count($h, ' g18f-post"') === GWF_PAGE && preg_match('/href="g18\.php\?s=beitraege&amp;c=([^"]+)"/', $h, $mm) === 1, '24 je Seite, Verweis auf ältere');
$cur = rawurldecode($mm[1] ?? '');
$h2 = $page($A, GWF_SECTION, $cur);
t(str_contains($h2, 'Testbeitrag P30') && str_contains($h2, 'Zum Anfang') && !str_contains($h2, 'Testbeitrag K1<'), 'Blättermarke: nächste Seite');
t(!str_contains($page($A, GWF_SECTION, '"><script>x'), '<script>x') && str_contains($page($A, GWF_SECTION, 'x'), 'Testbeitrag K1'), 'kaputte Blättermarke → erste Seite, keine Ausgabe der Eingabe');
$shut = function (string $name, callable $on, callable $off, int $uid = 0) use ($A, $page, $norm, $content, $media404, $cur, $m1, $as) {
    $uid = $uid ?: $A;
    $on($uid);
    // Sitzung nach dem Umstellen nicht neu aufbauen (2FA-Zustand bleibt, wie ihn $on gesetzt hat)
    $u = user_load($uid);
    $p = g18_render_shell(['me' => $u, 's' => GWF_SECTION, 'c' => $cur]);
    $clean = !str_contains($p, 'Testbeitrag') && !str_contains($p, 'gwm=') && !str_contains($p, 'strip.php?m=') && !str_contains($p, 'g18f-post');
    $r = g18f_media_response($u, $m1);
    $off($uid);
    t($clean && $r[0] === 404 && $r[2] === '', "Tor zu ($name): keine Beiträge, keine Bilder – auch mit Blättermarke und direkter Bildadresse");
};
$nothing = fn() => null;
$shut('Not-Aus', fn() => set_setting('discord_nsfw_off', '1'), fn() => set_setting('discord_nsfw_off', ''));
$shut('Not-Aus, Besitzerin', fn() => set_setting('discord_nsfw_off', '1'), fn() => set_setting('discord_nsfw_off', ''), $owner);
$shut('Wartung', fn() => set_setting('maintenance', '1'), fn() => set_setting('maintenance', '0'), $owner);
$shut('ohne 2FA', fn() => test_2fa_off(), $nothing);
$shut('Einwilligung', fn($u) => $consent($u, false), fn($u) => $consent($u, true));
$shut('Opt-in', fn($u) => $db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$u]), fn($u) => g18_optin_set($as($u), true, true));
$consent($A, true);
$shut('Ein-Klick-Privat', fn($u) => set_setting('nx_priv_' . strtolower($vidOf($u)), json_encode(['on' => true])), fn($u) => set_setting('nx_priv_' . strtolower($vidOf($u)), ''));
$shut('Schalter aus', fn() => set_setting(GWF_ON_SETTING, '0'), fn() => set_setting(GWF_ON_SETTING, '1'));
t($media404(0, $m1) && $media404($NG, $m1) && $media404($A, str_repeat('0', 24)) && $media404($A, $mPend) && $media404($A, '../x'), 'Bild: Gast, ohne Recht, unbekannt, wartend, Unsinn → dieselbe leere 404');
$uNG = $as($NG);
t($norm(g18_render_shell(['me' => $uNG, 's' => GWF_SECTION])) === $norm(g18_render_shell(['me' => $uNG, 's' => 'gibtsnicht'])) && !$content($page($NG)), 'ohne Tor: dieselbe neutrale Seite wie bei jedem anderen Wert');
$neutral = g18_render_neutral('recht', false, g18f_exit_box($as($NG))) . g18_render_optin('', g18f_exit_box($as($NG)));
t(!str_contains($neutral, 'Beiträge') && !str_contains($neutral, 'g18f') && !str_contains($neutral, 'Freigaben'), 'ohne eigene Freigabe: neutrale Seiten ohne jeden Hinweis');
$x = $as($A); g18f_post($x, 'g18f_images', ['on' => '1']);
t(g18f_media_response($as($A), $m1)[0] === 200 && g18f_media_response($as($A), $m1)[2] === $gif && in_array('Cache-Control: no-store, private, max-age=0', g18f_media_response($as($A), $m1)[1], true), 'Bild mit Tor: no-store, private');
g18f_post($as($B), 'g18f_revoke', ['src' => 'comm']);
t($media404($A, $m1), 'nach Widerruf sofort weg');
g18f_post($as($B), 'g18f_share', ['src' => 'comm', 'ok' => '1']);

// ---------- Freigabe gesperrt (gwf_share_locked) ----------
if (!function_exists('gwf_share_locked')) { function gwf_share_locked(int $uid): bool { return !empty($GLOBALS['__g18f_locked'][$uid]); } }
$lock = function (int $uid, bool $on) use ($db) {
    if (!in_array('gwf_strike', db_tables($db), true)) { $GLOBALS['__g18f_locked'][$uid] = $on; return; }
    $db->prepare('DELETE FROM gwf_strike WHERE user_id = ?')->execute([$uid]);
    if ($on) foreach ([1, 2] as $i) $db->prepare("INSERT INTO gwf_strike (src, ref, user_id, at) VALUES ('comm', ?, ?, ?)")->execute([(string)(900000 + $i), $uid, time()]);
};
g18f_post($as($C), 'g18f_revoke', ['src' => '']); strip_optin_set($as($C), true);
$lock($C, true);
$h = $page($C);
t(str_contains($h, 'g18f-locked') && !str_contains($h, 'value="g18f_share"') && !str_contains($h, 'In GhostStrip freigeben') && !str_contains($h, 'data-g18f-src="comm"'), 'gesperrt: Hinweis statt Erteilen');
t(str_contains($h, 'data-g18f-src="strip"') && str_contains($h, 'value="g18f_revoke"'), 'gesperrt: eine noch aktive Freigabe bleibt zurücknehmbar');
g18f_post($as($C), 'g18f_revoke', ['src' => 'strip']);
$h = $page($C);
$as($C); $x = strip_optin_form_html($C, 'strip') . strip_optin_form_html($C);
t(substr_count($x, 'gs-optin-locked') === 2 && !str_contains($x, '<form') && !str_contains($x, 'Meine Beiträge freigeben') && throws(fn() => strip_optin_set($as($C), true), '/gesperrt/'), 'gesperrt: auch in GhostStrip und den Medien ein ruhiger Hinweis statt des Knopfs');
t(!strip_optin_on($C) && str_contains($h, 'g18f-locked') && !str_contains($h, 'data-g18f-src=') && !str_contains($h, 'Du hast nichts freigegeben.'), 'gesperrt ohne Freigabe: nur der Hinweis');
$lock($C, false);
t(!str_contains($page($C), 'g18f-locked') && str_contains($page($C), 'value="g18f_share"'), 'Sperre aufgehoben: wieder wie vorher');

// ---------- Schalter aus / Ghost18 aus: Zurücknehmen geht immer ----------
set_setting(GWF_ON_SETTING, '0');
$h = $page($B);
t(str_contains($h, 'href="g18.php?s=beitraege"') && str_contains($h, 'data-g18f-src="comm"') && !str_contains($h, 'Testbeitrag'), 'Schalter aus, Freigabe noch da: nur Zurücknehmen');
set_setting(GWF_ON_SETTING, '1');
g18_optin_set($as($B), false);
$box = g18f_exit_box($as($B));
t(g18f_has_share($as($B)) && str_contains($box, 'Auch meine Freigaben zurücknehmen') && str_contains($box, 'value="g18f_revoke"') && gwf_share_on($B, 'comm') && strip_optin_on($B), 'Ghost18 ausgeschaltet: Freigaben bleiben, Knopf zum Zurücknehmen');

// ---------- Export ----------
$x = gwf_export($as($B));
t($x !== null && array_keys($x) === ['freigaben', 'ghoststrip_freigabe', 'nachweise'], 'Ghost18 ausgeschaltet: bestehende Freigaben stehen im Export (ohne Meldungen/Ausblendungen)');
$x2 = gwf_export($as($C));
t($x2 === null || !isset($x2['meldungen']), 'keine Angaben über andere');
t(gwf_export(null) === null && gwf_export(array_merge(user_load($B), ['preview' => 1])) === null, 'ohne Anmeldung bzw. in der Rollen-Vorschau kein Export');
$uB = $as($B); test_2fa_off();
t(twofa_no2fa_reason($uB, G18F_REVOKE_ACT) === '' && !in_array('g18f_share', TWOFA_NO2FA_FREE, true) && !in_array('g18f_switch', TWOFA_NO2FA_FREE, true), 'Zurücknehmen auch ohne 2FA, Erteilen und Schalter nie');
set_setting('discord_nsfw_off', '1');
g18f_post($as($B), 'g18f_revoke', ['src' => '']);
t(!gwf_share_on($B, 'comm') && !strip_optin_on($B) && g18f_exit_box($as($B)) === '<p class="g18-msg" role="status">' . e('Freigabe zurückgenommen – wirkt ab dem nächsten Abruf.') . '</p>', 'alle zurücknehmen (auch bei Not-Aus), danach kein Kasten mehr');
set_setting('discord_nsfw_off', '');

// ---------- neutrale Seiten: nur Meldungen zum Zurücknehmen; Bilder nach geschlossenem Tor wieder verborgen ----------
$as($C); $_SESSION['g18f_msg'] = GWF_REPORT_THANKS; $_SESSION['g18f_show'] = $C; $_SESSION['g18f_filter'] = 'comm';
t(g18f_exit_box(user_load($C)) === '' && !isset($_SESSION['g18f_msg'], $_SESSION['g18f_show']) && !isset($_SESSION['g18f_filter']), 'Tor zu: Meldungen der Ansicht erscheinen nicht, „Bilder zeigen“ ist zurückgesetzt');
// welche Formular-Aktionen gibt es für wen?
$acc = fn(?array $u): array => array_values(array_filter(array_merge(G18F_ACTS, ['g18f_gibtsnicht']), fn($a) => g18f_accepts($u, $a)));
$consent($C);
t($acc(null) === [] && $acc($as($NG)) === [] && $acc(array_merge($as($A), ['preview' => 1])) === [] && $acc($as($A)) === array_values(array_diff(G18F_ACTS, ['g18f_switch'])) && $acc($as($SU)) === G18F_ACTS, 'Aktionen: Gast, ohne Recht, Rollen-Vorschau keine; Mitglied ohne Schalter; RootAdmin alle');
set_setting(GWF_ON_SETTING, '0');
$x = $acc($as($A)); g18f_post($as($A), 'g18f_share', ['src' => 'comm', 'ok' => '1']);
$db->prepare('INSERT INTO gwf_share (user_id, src, uname, ver, created) VALUES (?, ?, ?, ?, ?)')->execute([$C, 'comm', (string)user_load($C)['username'], GWF_SHARE_VER, time()]);
$y = $acc($as($C)); $u = $as($C); $b = g18f_post($u, 'g18f_revoke', ['src' => 'comm']);
t($x === [] && !gwf_share_on($A, 'comm') && $y === ['g18f_revoke', 'g18f_hint', 'g18f_hide'] && !gwf_share_on($C, 'comm') && $b === 'g18.php' && ($_SESSION['g18_msg'] ?? '') === G18F_REVOKED && !isset($_SESSION['g18f_msg']), 'Schalter aus: nur Zurücknehmen; danach Übersicht mit Meldung, keine Adresse der Ansicht');
unset($_SESSION['g18_msg']); set_setting(GWF_ON_SETTING, '1');
t(g18f_post($as($A), 'g18f_filter', ['src' => ['x'], 'c' => ['y']]) === G18F_URL, 'Felder als Liste statt Text: kein Fehler');

// ---------- Melden ----------
g18f_post($as($C), 'g18f_share', ['src' => 'comm', 'ok' => '1']);
$K9 = $post($vC, 'Testbeitrag Meldefall', $now - 3);
g18f_post($as($A), 'g18f_report', ['src' => 'comm', 'ref' => $K9, 'reason' => '', 'note' => '']);
t(str_contains($page($A), 'Bitte einen Grund wählen.'), 'Melden ohne Grund: Meldung');
g18f_post($as($A), 'g18f_report', ['src' => 'comm', 'ref' => $K9, 'reason' => 'minor', 'note' => 'Testnotiz']);
$h = $page($A);
t(str_contains($h, e(GWF_REPORT_THANKS)) && !str_contains($h, 'Testbeitrag Meldefall'), 'Melden über das Formular: Dank, Beitrag sofort weg');
t(g18f_post($as($A), 'g18f_hint', ['c' => 'https://x.test/?a=1']) === G18F_URL, 'Weiterleitung nur auf die eigene Adresse');

// ---------- Texte, Wörterbuch ----------
$pr = g18_text_prompt('beitraege');
$keys6 = ['beitraege_title', 'beitraege_intro', 'beitraege_optin_hint', 'beitraege_empty', 'beitraege_report_hint', 'consent_beitraege'];
t(g18_text_group_keys('beitraege') === $keys6 && !array_filter($keys6, fn($k) => !str_contains($pr, '- ' . $k . ' (')) && str_contains($pr, 'never minors') && str_contains($pr, 'no violent or animal pornography'), 'Grok-Auftrag: genau diese Schlüssel, harte Grenzen');
$pub = [];
foreach (array_merge(glob($root . '/assets/{js,css,i18n}/*', GLOB_BRACE) ?: [], [$root . '/community.php', $root . '/search.php', $root . '/api.php', $root . '/sitemap.php']) as $f)
    if (is_file($f) && preg_match('/s=beitraege|gwf_|gwfeed|beitraege_/', (string)file_get_contents($f))) $pub[] = substr($f, strlen($root) + 1);
t($pub === [], 'nichts in öffentlichen Dateien' . ($pub ? ': ' . implode(', ', $pub) : ''));

// ---------- echte Aufrufe über HTTP ----------
set_setting(GWF_ON_SETTING, '1');
g18_optin_set($as($B), true, true); $consent($B); g18f_post($as($B), 'g18f_share', ['src' => 'comm', 'ok' => '1']);
require __DIR__ . '/_g18feed_http.php';

echo "\n" . ($fails ? "✘ $fails von $n Tests fehlgeschlagen ($engine)" : "✔ $n Tests bestanden ($engine)") . "\n";
rmrf($tmp);
exit($fails ? 1 : 0);
