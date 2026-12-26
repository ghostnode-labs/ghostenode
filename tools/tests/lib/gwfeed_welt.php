<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test-Hilfe (nur Tests): Wegwerf-Welt der internen Ansicht für gwfeed_social_test.php und gwfeed_leak_test.php (Konten, Tore, Attrappen für
 * Darkroom, GhostStrip-Index, Community und GhostSocials). Wird NACH dem Kopf des Tests eingebunden.
 */
require_once __DIR__ . '/../_2fa.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gngwfw-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/sv'); mkdir(SV_DIR, 0700, true);
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.61'; $_SERVER['HTTP_HOST'] = 'site.test'; $_SERVER['HTTPS'] = 'on'; $_SERVER['SCRIPT_NAME'] = '/g18.php';
$root = realpath(__DIR__ . '/../../..');
require $root . '/inc/core/pages.php';
putenv('GN_SOZAPI_ENV=' . $tmp . '/none.env'); putenv('GN_SOZAPI_KID=k1'); putenv('GN_SOZAPI_URL=http://127.0.0.1:18999'); putenv('GN_SOZAPI_KID_PREV'); putenv('GN_SOZAPI_SECRET_PREV');
require __DIR__ . '/gwfeed_fork.php';
putenv('GN_SOZAPI_SECRET=' . GWF_FORK_SECRET); putenv('GN_TEST_FORK=' . $tmp . '/fork.json'); gwf_fork_set([]);
require_once $root . '/inc/core/roles.php';
require_once $root . '/inc/core/accounts.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/ghost18.php';
require_once $root . '/inc/modules/strip.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/adult94.php';
require_once $root . '/inc/modules/gwfeed.php';
require_once $root . '/inc/modules/sozapi.php';
test_2fa_boot($tmp); ob_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
require_once $root . '/inc/modules/oauth.php'; require_once $root . '/inc/core/sitenav.php';
oa_schema();
$cid = 'gnc_' . bin2hex(random_bytes(12));
site_db()->prepare('INSERT INTO oauth_apps (user_id, name, client_id, secret_hash, redirects, homepage, created) VALUES (0, ?, ?, ?, ?, ?, ?)')->execute(['GhostSocials Test', $cid, '', json_encode(['https://social.site.test/auth/callback']), 'https://social.site.test/', time()]);
set_setting('mastodon_oidc_client', $cid); sitenav_service_urls(true); sozapi_cfg(true);
$db = site_db(); acc_schema(); gwf_schema(); strip_schema(); $cdb = nc_db();
$tag = bin2hex(random_bytes(3));
set_setting('discord_nsfw_off', ''); set_setting('maintenance', '0'); set_setting('adult_stage', ''); set_setting('darkroom_sperre', ''); set_setting('nsfw_cfg', '{}');
set_setting(STRIP_ON_SETTING, '1'); set_setting(GWF_ON_SETTING, '');
if (db_is_mysql()) {   // gleiche Testdatenbank: frühere Läufe zählen nicht
    foreach (['gwf_share', 'gwf_share_log', 'gwf_hidden', 'gwf_reports', 'gwf_strike', 'gwf_report_block', 'strip_optin', 'g18_optin', 'g18_consent'] as $tb) $db->exec('DELETE FROM ' . $tb);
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
$base = ['darkroom.access', 'nsfw.browse', 'media.browse', 'community.use', 'social.access'];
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

// ---------- GhostStrip-Beiträge (Index) ----------
$now = time(); $vB = $vidOf($B); $vC = $vidOf($C);
$f1 = str_repeat('a', 32) . '.jpg'; file_put_contents("$SD/m/$f1", "\xff\xd8\xff\xe0JFIFtest");
$sid = fn(int $i) => sprintf('%024x', $i);
$sp = fn(int $i, int $uid, int $at, string $cap, string $name = 'Testkonto', string $alt = '') =>
    ['id' => $sid($i), 'sub' => (string)$uid, 'user' => 'testkonto' . $uid, 'name' => $name, 'caption' => $cap, 'at' => $at, 'media' => [['f' => $f1, 'mime' => 'image/jpeg', 'w' => 1, 'h' => 1, 'alt' => $alt]]];
$SP = [];
$ix = function (array $posts) use ($SD) { $f = "$SD/index.json"; file_put_contents($f, json_encode(['v' => 1, 't' => time(), 'posts' => array_values($posts)])); chmod($f, 0640); };
$SP[1] = $sp(1, $B, $now - 100, 'Testbeitrag S1'); $ix($SP);

// ---------- Community-Beiträge und Bilder ----------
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
