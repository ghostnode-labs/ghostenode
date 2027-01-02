<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: „Ansicht als Rolle“ ist in GhostCommunity, Nexus Web und Furry Hub nur lesen (inc/core/viewonly.php).
 * Alle Aktionen werden aus dem Quelltext gesammelt. Jede muss entweder in der Lese-Liste (VO_READ/VO_CLUB_READ) oder unten als schreibend
 * stehen – eine neue, nirgends geführte Aktion lässt den Test scheitern. Dann laufen sie einzeln per HTTP in der Vorschau: Lese-Aktionen
 * werden nicht gesperrt, alle anderen schon, und die Datenbank bleibt unverändert. Nur Testkonten, Wegwerf-Ordner, Netz nur 127.0.0.1
 * (VRChat ist eine Attrappe, alles andere läuft in einen toten Proxy).
 *   php tools/tests/viewonly_test.php   (SQLite)     php tools/ci/my.php tools/tests/viewonly_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnvo-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
ob_start();   // Ausgabe erst am Ende: so lässt sich unten noch eine Sitzung im selben Lauf starten
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/nexusplus.php';
require_once $root . '/inc/modules/ghostid.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/furhub.php';
require_once $root . '/inc/modules/adult94.php';
const A94_ON = A94_PRIVATE_ON_ACT;
require_once __DIR__ . '/_csrf.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

// ---------------------------------------------------------------- 1. Aktionen aus dem Quelltext
$src = fn(string $f) => (string)file_get_contents($root . '/' . $f);
$body = function (string $file, string $fn) use ($src): string {
    if (!preg_match('~^function ' . $fn . '\(.*?^}~ms', $src($file), $m)) { t(false, "Funktion $fn in $file nicht gefunden"); return ''; }
    return $m[0];
};
$cases = function (string $code, string $re = "~case '([a-z0-9_]+)':~"): array { preg_match_all($re, $code, $m); return $m[1]; };

$clubSubs = array_merge($cases($body('inc/modules/clubs.php', 'cl_action_base')), $cases($body('inc/modules/clubs2.php', 'cl2_action')),
    $cases($body('inc/modules/clubs4.php', 'cl4_action')), $cases($body('inc/modules/adult.php', 'ad_action')), $cases($body('inc/modules/adult99.php', 'ad99_action')), CLV_ACTIONS, GID_CLUB_ACTS);
foreach (['inc/modules/clubs3.php' => ['cl3_action', '~in_array\(\$a, \[([^\]]*)\]~'], 'inc/modules/clubs4.php' => ['cl4_action', '~\$acts = \[([^\]]*)\]~']] as $f => [$fn, $re]) {
    if (!preg_match($re, $body($f, $fn), $m)) { t(false, "Aktionsliste in $fn nicht gefunden"); continue; }
    $clubSubs = array_merge($clubSubs, $cases($m[1], "~'([a-z0-9_]+)'~"));
}
$clubSubs = array_values(array_unique($clubSubs));

$gid = $body('inc/modules/ghostid.php', 'gid_action_raw');
$community = array_merge($cases($gid), NW_ROOM_ACTS_SRC($src), $cases($body('inc/modules/furry.php', 'fy_action')),
    $cases($src('community.php'), "~\\\$_POST\['act'\] \?\? ''\) === '([a-z0-9_]+)'~"));
function NW_ROOM_ACTS_SRC(callable $src): array { preg_match('~const NW_ROOM_ACTS = \[(.*?)\];~s', $src('inc/modules/community_rooms.php'), $m); preg_match_all("~'([a-z_]+)'~", $m[1] ?? '', $x); return $x[1]; }
require_once $root . '/inc/modules/gchooks.php';
foreach (GC_ACTS as $prefix => [$file, $fn]) {
    if (!is_file($root . '/inc/modules/' . $file)) continue;
    $subs = $cases($body('inc/modules/' . $file, $fn), "~\\\$sub [!=]== '([a-z_]+)'~");
    // feste Aktionslisten (GCE_ACTS) und switch-Zweige: so fällt jede neue enc_-Aktion auf
    if ($fn === 'gce_action') { require_once $root . '/inc/modules/' . $file; $subs = array_values(array_unique(array_merge(GCE_ACTS, $cases($body('inc/modules/' . $file, $fn))))); }
    t(count($subs) > 0, "Unteraktionen von $fn gefunden");
    foreach ($subs as $s) $community[] = $prefix . $s;
}
foreach ($clubSubs as $s) $community[] = 'club_' . $s;
$community = array_values(array_unique($community));

preg_match('~^if \(\$_SERVER\[\'REQUEST_METHOD\'\] === \'POST\'\) \{.*?^}~ms', $src('nexus.php'), $m);
$post = $m[0] ?? '';
preg_match_all('~^ {16}case .*$~m', $post, $lines);
$nexus = $cases(implode("\n", $lines[0]), "~case '([a-z0-9_]+)':~");
$nexus = array_merge($nexus, $cases($post, "~\\\$act === '([a-z0-9_]+)'~"), $cases($body('inc/modules/nexusweb.php', 'nxweb_action_raw'), "~case '(nw_[a-z0-9_]+)':~"),
    $cases($body('inc/modules/nexusplus.php', 'nxp_action'), "~case '(nxp_[a-z0-9_]+)':~"), $cases($body('inc/modules/redditprivate.php', 'rp_action'), "~'(rp_[a-z0-9_]+)'~"));
foreach ($clubSubs as $s) $nexus[] = 'nw_club_' . $s;
foreach ($cases($body('inc/modules/wiki.php', 'sb_action')) as $s) $nexus[] = 'nw_sb_' . $s;
$nexus = array_values(array_unique($nexus));

preg_match('~switch \(\(string\)\$_GET\[\'api\'\]\) \{.*?^        }~ms', $src('furhub.php'), $m);
preg_match_all('~^ {12}case \'([a-z0-9_]+)\':~m', $m[0] ?? '', $x);
$furhub = $x[1];
t(count($community) > 90 && count($nexus) > 150 && count($furhub) > 15, 'Aktionen gefunden: community ' . count($community) . ', nexus ' . count($nexus) . ', furhub ' . count($furhub));

// ---------------------------------------------------------------- Schreibende Aktionen (ausdrücklich geführt)
$words = fn(string $s) => preg_split('/\s+/', trim($s));
$clubWrite = $words('create update join leave manage post post_mod gallery_add gallery_del event_save event_cancel event_plan rsvp ban unban appeal appeal_decide
    queue_decide wordfilter ticket_new ticket_reply partner_request partner_answer invite_new invite_delete mod_role mod_ban mod_unban task_add task_set
    task_delete goal_save goal_delete attend_set chat_link stage_open stage_hand stage_grant voice_set voice_room voice_room_del event_voice
    door door_check couple_invite couple_answer couple_edit couple_end tpl_get tpl_save tpl_rate tpl_del tpl_queue tpl_license tpl_report tpl_reports');
$write = [
    'community.php' => array_merge($words('profile_save post edit delete react report queer_consent queer_save upload save follow block
        room_join room_leave room_server_create room_send room_delete room_category_save room_category_delete room_channel_save room_channel_delete
        room_role_save room_role_delete room_role_assign room_overwrite room_invite priv_set flog_set flog_clear fursona_save fursona_vis fursona_ref_remove
        voiceweb_token voiceext_code album_create album_invite album_put
        enc_members enc_history enc_send enc_delete enc_report enc_pins enc_pin enc_unpin enc_queue enc_done enc_sanction'),   // enc_: auch die lesenden stehen nicht in VO_READ
        array_map(fn($s) => "club_$s", $clubWrite)),
    'nexus.php' => array_merge($words('login verify cancel_login logout client_token_create client_token_revoke client_osc client_preset_save client_preset_delete
        client_log_clear note_save invite_self request_invite friend_request unfriend notif_act notif_clear notif_accept notif_hide status group_request
        group_invite group_kick group_ban group_unban group_represent push_sub push_unsub push_prefs push_test calendar_link ics_reset cal_follow cal_create
        cal_delete file_delete print_delete set_icon file_upload fav_set fav_remove local_group fav_group_rename history_clear avatar_fav invite_many watch
        group_share discord_share world_fav instance_create invite tr_key tr_prefs translate tr_test avatar_select moderate unmoderate profile_save group_post
        group_post_delete group_join group_leave group_role settings nw_nsfw nw_save nw_follow nw_req_send nw_req_answer nw_req_withdraw nw_sess_start
        nw_sess_answer nw_sess_end nw_post nw_edit nw_delete nw_react nw_report nw_upload nw_profile_save nw_mod nw_sb_save nw_sb_review nw_sb_tag
        nw_sb_creator_save nw_sb_queue_decide nxp_device_remove nxp_wish_add nxp_wish_update nxp_wish_delete nxp_toy_send nxp_toy_link_create nxp_toy_link
        nxp_toy_log_clear rp_list rp_random rp_auto'), array_map(fn($s) => "nw_club_$s", $clubWrite),
        $cases($body('inc/modules/redditprivate.php', 'rp_action'), "~'(rp_[a-z0-9_]+)'~")),
    'furhub.php' => $words('react sona_save sona_delete sona_like img_upload pet_save pet_restore card_save card_delete ud_save gb_add gb_delete'),
];
$all = ['community.php' => $community, 'nexus.php' => $nexus, 'furhub.php' => $furhub];
foreach ($all as $page => $acts) {
    $unknown = []; $both = [];
    foreach ($acts as $a) {
        $club = preg_match('~^(?:nw_)?club_(.+)$~', $a, $c) ? $c[1] : null;
        $read = $club !== null ? in_array($club, VO_CLUB_READ, true) : in_array($a, VO_READ[$page], true);
        if (!$read && !in_array($a, $write[$page], true)) $unknown[] = $a;
        if ($read && in_array($a, $write[$page], true)) $both[] = $a;
    }
    t(!$unknown, "$page: jede Aktion ist geführt" . ($unknown ? ' – NEU: ' . implode(', ', $unknown) : ''));
    t(!$both, "$page: keine Aktion zugleich lesend und schreibend" . ($both ? ' – ' . implode(', ', $both) : ''));
}
// Regeln der Sperre selbst
t(!vo_allowed('community.php', 'ganz_neu', []) && !vo_allowed('nexus.php', 'club_list', []) && !vo_allowed('community.php', 'nw_club_list', [])
    && !vo_allowed('nexusneu.php', 'state', []) && !vo_allowed('ganzneu.php', 'me', ['action' => 'look']) && vo_page('/x/nexusneu.php') === 'nexusneu.php'
    && vo_page('/ganzneu.php') === 'ganzneu.php' && vo_page('/admin.php') === '' && vo_page('/sperre.php') === '', 'unbekannt = gesperrt, auch auf neuen Seiten; Zentrale und Sperrschirm ausgenommen');
t(!vo_allowed('community.php', 'me', ['gcweb' => 'profile']) && !vo_allowed('community.php', 'me', ['gcpriv' => 'x']) && vo_allowed('community.php', '', ['gcpriv' => 'off']), 'Formular-POST bleibt gesperrt, auch mit Lese-act');
t(vo_allowed('nexus.php', 'nxp_toy_send', ['c' => 'stop']) && !vo_allowed('nexus.php', 'nxp_toy_send', ['c' => 'set']) && vo_allowed('nexus.php', 'nxp_toy_link', ['do' => 'end'])
    && !vo_allowed('nexus.php', 'nxp_toy_link', ['do' => 'accept']) && vo_allowed('nexus.php', 'nw_sess_end', []), 'Stopp/Safeword gehen immer');
t(vo_allowed('community.php', 'room_mod', ['do' => 'queue']) && !vo_allowed('community.php', 'room_mod', ['do' => 'delete']) && !vo_allowed('nexus.php', 'discord_online', ['save' => '1'])
    && !vo_allowed('nexus.php', 'avatar_providers', ['save' => '1']), 'schreibende Zweige von Lese-Aktionen gesperrt');
t(!vo_active(), 'ohne Web-Sitzung nie Vorschau (Apps, Bot, API)');
t(vo_allowed('nexus.php', 'nw_nsfw', ['on' => '0']) && vo_allowed('nexus.php', 'nw_nsfw', []) && !vo_allowed('nexus.php', 'nw_nsfw', ['on' => '1'])
    && vo_allowed('nexus.php', 'nw_req_withdraw', ['id' => '1']), 'NSFW ausschalten und Anfrage zurückziehen gehen, einschalten nicht');

// ---------------------------------------------------------------- 2. Testdaten
$db = site_db(); $tag = bin2hex(random_bytes(3));
$perms = ['community.use', 'vrcx.access', 'links.edit', 'furhub.moderate', 'nexus.community', 'docs.access', 'calendar.edit'];
$role = function (string $name) use ($db, $tag, $perms): int {
    $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]);
    $id = (int)$db->lastInsertId();
    foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]);
    return $id;
};
$R = $role('VOUSER'); $PR = $role('VOSICHT');
$U = auth_create('vou' . $tag, 'Test-Passwort-123!', $R, 'VO Person');        // VRChat verbunden
$G = auth_create('vog' . $tag, 'Test-Passwort-123!', $R, 'VO Ohne VRChat');   // nur GhostID, noch nie in der Community
$O = auth_create('voo' . $tag, 'Test-Passwort-123!', $R, 'VO Andere');
$vid = 'usr_' . str_repeat('a', 8) . '-1111-2222-3333-' . str_repeat('b', 12);
$fake = $tmp . '/vrc.php';
file_put_contents($fake, '<?php header("Content-Type: application/json"); $p = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' file_put_contents(' . var_export($tmp . '/vrc.log', true) . ', $_SERVER["REQUEST_METHOD"] . " " . $p . "\n", FILE_APPEND);'
    . ' if (preg_match("~^/(worlds|avatars|groups|users)/[a-z]+_~", $p, $m)) echo json_encode(["id" => basename($p), "name" => "X", "displayName" => "X"]); else echo "[]";');
$port = function (): int { $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int)explode(':', stream_socket_get_name($s, false))[1]; fclose($s); return $p; };
$vport = $port(); $wport = $port();
set_setting('vrc_api_base', 'http://127.0.0.1:' . $vport);
vrc_save_account($U, ['id' => $vid, 'displayName' => 'VO Person'], ['auth' => 'authcookie_test']);
$other = gid_who(user_load($O));
$room = 0;
$me = gid_who(user_load($U));
$postId = (int)(gid_action(user_load($U), 'post', ['text' => 'Testbeitrag #vo'])['post']['id'] ?? 0);
gid_action(user_load($O), 'post', ['text' => 'Antwort', 'parent' => $postId]);
gid_action(user_load($O), 'follow', ['id' => (string)$me['vrc_id'], 'on' => '1']);
$club = gid_action(user_load($U), 'club_create', ['data' => ['name' => 'VO Club ' . $tag, 'slug' => 'vo-' . $tag, 'descr' => 'Test', 'listed' => true]]);
$slug = (string)($club['club']['slug'] ?? $club['slug'] ?? '');
foreach (gid_action(user_load($U), 'room_list', [])['rooms'] ?? [] as $c) if (!$room && empty($c['enc'])) $room = (int)$c['id'];
t($postId > 0 && $slug !== '' && $room > 0, "Testdaten angelegt (Beitrag $postId, Club $slug, Raum $room)");

// ---------------------------------------------------------------- 3. Server
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . ' chdir(' . var_export($root, true) . '); $u = (string)parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $f = ltrim($u, "/");'
    . ' if ($f === "__login") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_start_session(user_load((int)$_GET["uid"])); echo "ok"; exit; }'
    . ' if ($f === "__preview") { require_once "inc/core/common.php"; require_once "inc/core/auth.php"; auth_session(); if ((int)$_GET["rid"]) $_SESSION["auth"]["preview"] = (int)$_GET["rid"]; else unset($_SESSION["auth"]["preview"]); echo "ok"; exit; }'
    . ' if (preg_match("~^[A-Za-z0-9_-]+\\.php$~", $f) && is_file(' . var_export($root . '/', true) . ' . $f)) { $_SERVER["SCRIPT_NAME"] = "/" . $f; $_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/', true) . ' . $f; require $f; exit; }'
    . ' http_response_code(404);');
$dead = ['http_proxy' => 'http://127.0.0.1:1', 'https_proxy' => 'http://127.0.0.1:1', 'HTTPS_PROXY' => 'http://127.0.0.1:1', 'ALL_PROXY' => 'http://127.0.0.1:1', 'no_proxy' => '127.0.0.1', 'NO_PROXY' => '127.0.0.1'];
$start = function (int $p, string $script) use ($tmp, $dead) {
    $pr = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $p, $script], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, array_merge(getenv(), $dead));
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $p); $i++) usleep(100000);
    return $pr;
};
$procs = [$start($vport, $fake), $start($wport, $router)];
register_shutdown_function(function () use (&$procs, $tmp) {
    foreach ($procs as $p) if (is_resource($p)) { proc_terminate($p); proc_close($p); }
    exec('rm -rf ' . escapeshellarg($tmp));
});
$http = function (string $path, ?array $post = null, string $jar = 'j', bool $json = true) use ($wport, $tmp): array {
    $ch = curl_init('http://127.0.0.1:' . $wport . $path);
    $hdr = ['Origin: http://127.0.0.1:' . $wport];
    if ($post !== null) $hdr = array_merge($hdr, $json ? ['Accept: application/json'] : [], test_csrf_hdr($tmp . '/' . $jar));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => $hdr, CURLOPT_COOKIEJAR => $tmp . '/' . $jar, CURLOPT_COOKIEFILE => $tmp . '/' . $jar, CURLOPT_PROXY => ''];
    if ($post !== null) { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); unset($ch);
    return [$code, $r];
};
$blocked = function (array $r): bool { $j = json_decode($r[1], true); return $r[0] === 403 && (($j['error'] ?? '') === VO_MSG || str_contains($r[1], VO_MSG) || str_contains($r[1], htmlspecialchars(VO_MSG))); };

// Alle Daten außer reiner Sitzungs-/Protokoll-/Zähler-Buchhaltung
// ausgenommen auch: worlds (gemeinsamer Zwischenspeicher für Weltnamen), gid_public (technische Zuordnung Konto ↔ öffentliche Kennung, entsteht bei der ersten Ausgabe)
const VO_SKIP = '~^(user_sessions|sessions|audit|audit_log|rate_limits|nw_rate|logins|login_log|errors|error_log|sqlite_.*|log_queue|(fed_|nx_)?worlds|(nx_)?gid_public)$~i';
$snap = function () use ($tmp): array {
    $out = [];
    $read = function (PDO $p, array $tables, string $label) use (&$out) {
        foreach ($tables as $tb) {
            if (preg_match(VO_SKIP, $tb)) continue;
            $rows = array_map(fn($r) => json_encode($r, JSON_PARTIAL_OUTPUT_ON_ERROR), $p->query('SELECT * FROM `' . $tb . '`')->fetchAll(PDO::FETCH_ASSOC));
            if ($tb === 'settings') $rows = array_filter($rows, fn($r) => !preg_match('~schema|cron|task|vapid|last_run|csrf|fav_limits~i', $r));
            if ($tb === 'documents') $rows = array_filter($rows, fn($r) => !str_contains($r, 'countdown_data'));   // Seiten-Startinhalt, kein Stand einer Person
            sort($rows);
            if ($rows) $out[$label . $tb] = implode("\n", $rows);
        }
    };
    if (db_is_mysql()) {
        $c = db_config();
        $p = new PDO('mysql:host=' . $c['host'] . ';port=' . $c['port'] . ';dbname=' . $c['name'] . ';charset=utf8mb4', $c['user'], $c['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $read($p, $p->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), '');
    } else {
        foreach (glob(db_sqlite_dir() . '/*.sqlite') ?: [] as $f) {   // nie mit fopen lesen: das nähme diesem Prozess die SQLite-Sperren
            $p = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $read($p, $p->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN), basename((string)$f) . ':');
        }
    }
    return $out;
};
$diff = fn(array $a, array $b) => array_values(array_filter(array_unique(array_merge(array_keys($a), array_keys($b))), fn($k) => ($a[$k] ?? '') !== ($b[$k] ?? '')));

$params = ['id' => (string)$postId, 'club' => $slug, 'data' => json_encode(['club' => $slug, 'id' => 1, 'kind' => 'avatar']), 'room' => (string)$room, 'server' => '0',
    'seen' => '1', 'on' => '1', 'refresh' => '1', 'force' => '1', 'kind' => 'avatar', 'q' => 'test', 'name' => 'Neu', 'text' => 'Neu', 'emoji' => '👍', 'do' => 'queue', 'location' => 'wrld_' . str_repeat('1', 36) . ':1',
    'user' => $vid, 'group' => 'grp_00000000-1111-2222-3333-444444444444', 'world' => 'wrld_00000000-1111-2222-3333-444444444444', 'note' => 'x', 'status' => 'busy', 'content' => 'x'];
$special = function (string $a) use ($vid, $params): array {   // passende Kennungen je Aktion
    $x = $params;
    if (in_array($a, ['user', 'user_mutuals', 'user_mod', 'profile', 'nw_profile', 'fav_status', 'nxp_profile_extra'], true)) $x['id'] = $vid;
    if (str_starts_with($a, 'group')) $x['id'] = $params['group'];
    if ($a === 'world') $x['id'] = $params['world'];
    if ($a === 'avatar') $x['id'] = 'avtr_00000000-1111-2222-3333-444444444444';
    if ($a === 'fav_status') $x['kind'] = 'friend';
    return $x;
};
$call = function (string $page, string $a) use ($http, $special): array {
    if ($page === 'furhub.php') return $http('/furhub.php?api=' . $a, $special($a));
    return $http('/' . $page, ['act' => $a] + $special($a));
};
$forms = [['gcweb' => 'profile', 'public' => '1', 'slug' => 'vo' . $tag, 'bio' => 'x'], ['gcfury' => 'save', 'name' => 'Neu', 'vis' => 'all'], ['gcfury' => 'vis', 'vis' => 'all'],
    ['gcfury' => 'ref'], ['gcfury' => 'refdel'], ['gcpriv' => 'an'], ['gcpriv' => 'off', 'gcweb' => 'profile']];
$views = array_merge(['/community.php', '/community.php?v=furry&fs=1&q=a', '/nexus.php', '/furhub.php'], array_map(fn($v) => '/community.php?v=' . $v, array_keys(array_reduce(gc_menu_ids(), fn($c, $i) => $c + [$i => 1], []))));
function gc_menu_ids(): array { require_once dirname(__DIR__, 2) . '/inc/modules/community.php'; $ids = []; foreach (gc_menu() as [, , $items]) foreach ($items as $i) $ids[] = $i[0]; return $ids; }

foreach ([['U', $U, 'mit VRChat'], ['G', $G, 'nur GhostID']] as [$k, $uid, $label]) {
    $http('/__login?uid=' . $uid, null, 'j' . $k);
    $http('/__preview?rid=' . $PR, null, 'j' . $k);
}
// Aufwärmen: Tabellen/Einstellungen, die beim ersten Lesen entstehen (mit einem dritten Konto, ohne Vorschau)
$http('/__login?uid=' . $O, null, 'jw');
foreach (array_merge($views, ['/furhub.php?api=stats', '/furhub.php?api=pet']) as $v) $http($v, null, 'jw');

foreach ([['jU', 'mit VRChat'], ['jG', 'nur GhostID']] as [$jar, $label]) {
    $cp = fn(string $page, string $a) => $page === 'furhub.php' ? $http('/furhub.php?api=' . $a, $special($a), $jar) : $http('/' . $page, ['act' => $a] + $special($a), $jar);
    $before = $snap();
    $vrcStart = strlen((string)@file_get_contents($tmp . '/vrc.log'));
    foreach ($all as $page => $acts) {
        $wrongOpen = []; $wrongShut = []; $broken = [];
        foreach ($acts as $a) {
            $r = $cp($page, $a);
            $want = !vo_allowed($page, $a, $special($a));
            if ($want && !$blocked($r)) $wrongOpen[] = "$a({$r[0]})";
            if (!$want && $blocked($r)) $wrongShut[] = $a;
            if ($r[0] === 0 || ($r[0] >= 500 && $a !== 'voiceweb_channels')) $broken[] = "$a({$r[0]})";
        }
        t(!$wrongOpen, "$label $page: alle nicht gelisteten Aktionen gesperrt" . ($wrongOpen ? ' – offen: ' . implode(' ', $wrongOpen) : ''));
        t(!$wrongShut, "$label $page: Lese-Aktionen gehen" . ($wrongShut ? ' – gesperrt: ' . implode(' ', $wrongShut) : ''));
        t(!$broken, "$label $page: kein Serverfehler" . ($broken ? ' – ' . implode(' ', $broken) : ''));
        $d = $diff($before, $now = $snap());
        t(!$d, "$label $page: Datenbank unverändert" . ($d ? ' – geändert: ' . implode(', ', $d) : ''));
        $before = $now;
    }
    $bad = array_filter($forms, fn($f) => !$blocked($http('/community.php', $f, $jar)));
    t(!$bad, "$label: alle Formulare von community.php gesperrt");
    preg_match_all("~case '([a-z_]+)':~", $body('inc/modules/hub.php', 'hub_handle_post'), $hm);
    $hub = array_unique($hm[1]); $open = [];
    foreach ($hub as $h) foreach (['/furhub.php', '/furhub.php?api=stats'] as $url)   // die Sperre darf sich nicht von „act“/„api“ ablenken lassen
        if (!$blocked($http($url, ['hub_action' => $h, 'act' => 'stats', 'title' => 'x', 'url' => 'https://example.org', 'category' => 'x', 'new_category' => 'x'], $jar))) $open[] = "$h $url";
    t(count($hub) > 3 && !$open, "$label: alle " . count($hub) . ' hub_action-Werte gesperrt, auch mit act=stats' . ($open ? ' – offen: ' . implode(', ', $open) : ''));
    $bad = [];
    foreach ($views as $v) { [$c] = $http($v, null, $jar); if ($c >= 500 || $c === 0) $bad[] = "$v($c)"; }
    t(!$bad, "$label: alle Ansichten laden" . ($bad ? ' – ' . implode(' ', $bad) : ''));
    $d = $diff($before, $snap());
    t(!$d, "$label: Formulare und bloßes Ansehen ändern nichts" . ($d ? ' – geändert: ' . implode(', ', $d) : ''));
    $sent = preg_grep('~^(POST|PUT|DELETE) ~', explode("\n", substr((string)@file_get_contents($tmp . '/vrc.log'), $vrcStart)));
    t(!$sent, "$label: kein schreibender Aufruf an VRChat" . ($sent ? ' – ' . implode(' ', $sent) : ''));
}
// ---------------------------------------------------------------- Widerrufe in GhostCommunity: „aus“ geht, „ein“ nicht
require_once $root . '/inc/modules/gcprivacy.php';
require_once $root . '/inc/modules/gcqueer.php';
$http('/__login?uid=' . $U, null, 'jW');
$cc = fn(array $f) => $http('/community.php', $f, 'jW');
$val = fn(string $k) => (string)(function () use ($k, $U) { $st = gp_db()->prepare('SELECT v FROM gc_privacy WHERE uid = ? AND k = ?'); $st->execute([$U, $k]); $v = $st->fetchColumn(); $st->closeCursor(); return $v; })();
$consented = function () use ($vid, $U) { $st = gq_db()->prepare('SELECT COUNT(*) FROM gc_queer WHERE vrc_id IN (?, ?)'); $st->execute([$vid, 'gn_' . $U]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; };
$on = ['log_on' => '1', 'follow_visible' => '1', 'meet_on' => '1', 'net_on' => '1', 'voice_show' => 'channel'];
$give = function () use ($cc, $on) { foreach ($on as $k => $v) $cc(['act' => 'priv_set', 'k' => $k, 'v' => $v]); $cc(['act' => 'queer_consent', 'on' => '1']); };
$give();
t($val('net_on') === '1' && $val('voice_show') === 'channel' && $consented() === 1, 'ohne Vorschau: Einwilligungen erteilt');
$defs = []; foreach (GP_FIELDS as $k => [$ver, , $d]) if ($ver !== '') $defs[$k] = $d;
t($defs == VO_CONSENT_OFF, 'Werte „aus“ der Sperre = Standardwerte der Einwilligungen');
$http('/__preview?rid=' . $PR, null, 'jW');
foreach (['priv_set' => ['net_on', 'voice_show'], 'flog_set' => ['log_on', 'follow_visible', 'meet_on']] as $act => $ks) foreach ($ks as $k) {
    $r = $cc(['act' => $act, 'k' => $k, 'v' => '0' === VO_CONSENT_OFF[$k] ? '1' : 'friends']);
    t($blocked($r) && $val($k) === $on[$k], "Vorschau: $act $k ändern gesperrt");
    $r = $cc(['act' => $act, 'k' => $k, 'v' => VO_CONSENT_OFF[$k]]);
    t($r[0] === 200 && $val($k) === VO_CONSENT_OFF[$k], "Vorschau: $act $k ausschalten geht ({$r[0]})");
}
$r = $cc(['act' => 'queer_consent', 'on' => '0']);
t($r[0] === 200 && $consented() === 0, "Vorschau: queer_consent widerrufen geht ({$r[0]})");
$r = $cc(['act' => 'queer_consent', 'on' => '1']);
t($blocked($r) && $consented() === 0, 'Vorschau: queer_consent einwilligen gesperrt');
foreach (['priv_set' => 'net_on', 'flog_set' => 'log_on'] as $act => $k) t($blocked($cc(['act' => $act, 'k' => $k, 'v' => '1'])) && $val($k) === '0', "Vorschau: $act $k wieder einschalten gesperrt");
$http('/__preview?rid=0', null, 'jW'); $give(); $http('/__preview?rid=' . $PR, null, 'jW');
$r = $cc(['gcpriv' => 'off']);
t($r[0] === 303 && $val('net_on') === '0' && $val('voice_show') === 'none' && $val('log_on') === '0', "Vorschau: „Alle widerrufen“ geht ({$r[0]})");

// ---------------------------------------------------------------- eigenes Konto in admin.php
$acc = fn() => json_encode(site_db()->query('SELECT * FROM users WHERE id = ' . $U)->fetch(PDO::FETCH_ASSOC));
$before = $acc(); $open = [];
foreach (VO_ADMIN_DENY as $a) if (!$blocked($http('/admin.php', ['action' => $a, 'display_name' => 'Geändert', 'email' => 'neu@example.org', 'current' => 'Test-Passwort-123!', 'password' => 'Neu-Passwort-456!', 'password2' => 'Neu-Passwort-456!'], 'jW'))) $open[] = $a;
t(!$open && $acc() === $before, 'Vorschau: Änderungen am eigenen Konto in admin.php gesperrt' . ($open ? ' – offen: ' . implode(', ', $open) : ''));
$adm = $src('admin.php');
t(!array_filter(VO_ADMIN_DENY, fn($a) => !str_contains($adm, "'$a'")), 'jede Sperr-Aktion gibt es in admin.php');
foreach (['session_revoke', 'account_logout_everywhere', 'logout', 'preview_end'] as $a) t(vo_allowed('admin.php', '', ['action' => $a]), "Vorschau: $a bleibt erlaubt");
$r = $http('/admin.php', ['action' => 'account_logout_everywhere'], 'jW');
t($r[0] < 400, "Vorschau: andere Geräte abmelden läuft ({$r[0]})");
$http('/__login?uid=' . $U, null, 'jU'); $http('/__preview?rid=' . $PR, null, 'jU');   // die übrigen Sitzungen sind damit beendet

// ---------------------------------------------------------------- „aus“, Widerruf und Stopp: echte Aufrufe in der Vorschau (eigene Daten)
foreach (['ghost18', 'ghost18share', 'ghost18remote', 'gwfeed', 'ghost18feed', 'strip', 'chat18', 'age18acc', 'mailprog', 'webapi'] as $m) require_once $root . "/inc/modules/$m.php";
$RV = $role('VOAUS'); foreach (['discord.manage', 'mail.webmail'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$RV, $p]);
$PV = $role('VOAUSSICHT'); $db->prepare("INSERT INTO role_permissions (role_id, permission) VALUES (?, 'discord.manage')")->execute([$PV]);
$V = auth_create('vov' . $tag, 'Test-Passwort-123!', $RV, 'VO Aus');
$vv = 'usr_' . str_repeat('c', 8) . '-1111-2222-3333-' . str_repeat('d', 12);
vrc_save_account($V, ['id' => $vv, 'displayName' => 'VO Aus'], ['auth' => 'authcookie_test2']);
$http('/__login?uid=' . $V, null, 'jV');
gid_who(user_load($V));
nx_db()->prepare("UPDATE nexus_accounts SET nsfw_on = 1, age_status = '18+', age_src = 'web', age_checked = ?, age_until = ? WHERE vrc_id = ?")->execute([time(), time() + 86400 * 30, $vv]);
$sql = function (string $q, array $a = []) { $st = site_db()->prepare($q); $st->execute($a); $v = $st->fetchColumn(); $st->closeCursor(); return $v === false ? null : $v; };
$run = function (string $q, array $a = []) { site_db()->prepare($q)->execute($a); };
// ohne Recht und ohne etwas Eigenes: weiter „nicht gefunden“, auch in der Vorschau
$http('/__preview?rid=' . $PV, null, 'jV');
[$c, $b] = $http('/g18.php', null, 'jV');
t($c === 404 && !str_contains($b, '18+') && !str_contains($b, 'Ghost18'), "Vorschau ohne Recht und ohne Eigenes: g18.php verrät nichts ($c)");
g18_optin_on($V); strip_schema(); gwf_schema(); ch18_schema(); mp_enabled(); g18r_row('x');
$now = time();
$gid = str_repeat('ef', 10);
$seed = function () use ($run, $sql, $V, $O, $now, $tag, $gid) {
    foreach (['g18_optin' => 'user_id', 'g18_consent' => 'user_id', 'g18_share' => 'owner', 'g18_match_optin' => 'a', 'g18_remote_grant' => 'owner', 'strip_optin' => 'user_id', 'gwf_share' => 'user_id', 'chat18_optin' => 'user_id', 'age_manual_acc' => 'user_id'] as $tb => $col) $run("DELETE FROM $tb WHERE $col = ?", [$V]);
    $run('INSERT INTO g18_optin (user_id, adult_ok, on_at, updated) VALUES (?, 1, ?, ?)', [$V, $now, $now]);
    foreach (['remote', 'profil'] as $fe) $run("INSERT INTO g18_consent (user_id, feature, device, at) VALUES (?, ?, 'web', ?)", [$V, $fe, $now]);
    $run("INSERT INTO g18_share (owner, peer, kind, data, updated) VALUES (?, ?, 'freunde', 'x', ?)", [$V, $O, $now]);
    $run('INSERT INTO g18_match_optin (a, b, at) VALUES (?, ?, ?)', [$V, $O, $now]);
    $run("INSERT INTO g18_remote_grant (id, owner, partner, status, created, expires) VALUES (?, ?, ?, 'aktiv', ?, ?)", [$gid, $V, $O, $now, $now + 3600]);
    $run('INSERT INTO strip_optin (user_id, created, uname) VALUES (?, ?, ?)', [$V, $now, 'vov' . $tag]);
    $run("INSERT INTO gwf_share (user_id, src, uname, ver, created) VALUES (?, 'comm', ?, 'x', ?)", [$V, 'vov' . $tag, $now]);
    $run('INSERT INTO chat18_optin (user_id, created) VALUES (?, ?)', [$V, $now]);
    $run("INSERT INTO age_manual_acc (user_id, status, valid_until, granted_at, granted_by, nsfw_on) VALUES (?, 'aktiv', ?, ?, 'test', 1)", [$V, $now + 86400, $now]);
};
$cnt = fn(string $tb, string $col = 'user_id') => (int)$sql("SELECT COUNT(*) FROM $tb WHERE $col = ?", [$V]);
$post = fn(string $url, array $f) => $http($url, $f, 'jV', false);
set_setting('gwf_on', '1');   // Ansicht „Beiträge“ an: auch die GhostStrip-Freigabe ist dort zurückzunehmen
$seed();
// Neutrale Karte in der Vorschau: „Bereich ausschalten“ ausgegraut mit Hinweis, Freigaben zurück bedienbar, keine 18+-Inhalte
[$c, $b] = $http('/g18.php', null, 'jV');
t($c === 403 && str_contains($b, 'value="g18_optout"') && str_contains($b, 'value="g18f_revoke"') && preg_match('~value="g18_optout"[^<]*<button[^>]*disabled~', $b) === 1 && str_contains($b, VO_MSG_REVOKE) && !preg_match('~value="g18f_revoke"[^<]*<button[^>]*disabled~', $b) && !str_contains($b, 'g18-side') && !str_contains($b, 'value="g18_consent'), "Vorschau: g18.php zeigt nur die neutrale Karte, Ausschalten ausgegraut ($c)");
[$c, $b] = $http('/strip.php', null, 'jV');
t(str_contains($b, 'value="strip_optout"') && !preg_match('~<button[^>]*disabled[^>]*>Freigabe zurücknehmen~', $b) && !str_contains($b, 'gs-post'), "Vorschau: GhostStrip zeigt nur das Zurücknehmen ($c)");
[$c, $b] = $http('/chat18.php', null, 'jV');
t(str_contains($b, 'value="leave"') && !str_contains($b, 'value="join"'), "Vorschau: 18+-Chat zeigt nur das Austreten ($c)");
$nxSrc = fn(string $v) => nx_db()->prepare('UPDATE nexus_accounts SET age_src = ? WHERE vrc_id = ?')->execute([$v, $vv]);
$nxSrc('');   // der Schalter am Webseiten-Konto erscheint nur ohne Freigabe über das Nexus-Konto
[$c, $b] = $http('/me.php?tab=age', null, 'jV');
t(str_contains($b, 'NSFW ausschalten') && !preg_match('~<button[^>]*disabled[^>]*>NSFW ausschalten~', $b), "Vorschau: NSFW-Schalter „aus“ bedienbar ($c)");
$nxSrc('web');
// einschalten / ändern bleibt gesperrt
$st = fn() => [$cnt('g18_optin'), $cnt('g18_consent'), $cnt('g18_share', 'owner'), $cnt('strip_optin'), $cnt('gwf_share'), $cnt('chat18_optin'), (int)$sql('SELECT nsfw_on FROM age_manual_acc WHERE user_id = ?', [$V])];
$before = $st(); $open = [];
foreach ([['/g18.php', ['act' => 'g18_optin', 'adult_ok' => '1']], ['/g18.php', ['act' => 'g18_consent', 's' => 'toys']], ['/g18.php', ['act' => 'g18_consent_all', 'all' => '1']],
    ['/g18.php', ['act' => 'g18k_optin', 'on' => '1', 'peer' => $O]], ['/g18.php', ['act' => 'g18_tlang', 'v' => 'sex']], ['/g18.php', ['act' => 'g18f_share', 'src' => 'comm', 'ok' => '1']],
    ['/g18api.php', ['act' => 'g18k_share_put', 'peer' => $O, 'kind' => 'freunde', 'data' => 'y']], ['/g18api.php', ['act' => 'r_grant', 'partner' => $O]], ['/g18api.php', ['act' => 'r_app_do', 'do' => 'resume', 'id' => str_repeat('ab', 10)]],
    ['/g18api.php', ['act' => 'r_app_do', 'do' => 'accept']], ['/g18api.php', ['act' => 'r_app_do', 'do' => 'create']], ['/g18api.php', ['act' => 'r_cfg', 'rmax' => '100']],
    ['/strip.php', ['act' => 'optin']], ['/chat18.php', ['action' => 'join']], ['/me.php', ['action' => 'age18_nsfw', 'on' => '1']]] as [$u, $f])
    if (!$blocked($post($u, $f))) $open[] = $u . ' ' . json_encode($f);
t(!$open && $st() === $before, 'Vorschau: Einschalten und Ändern bleibt gesperrt' . ($open ? ' – offen: ' . implode('; ', $open) : ''));
// Module prüfen selbst noch einmal
$pu = ['preview' => ['role' => 'x']] + user_load($V); $soft = [];
foreach (['optin' => fn() => g18_optin_set($pu, true, true), 'consent' => fn() => g18_consent_set($pu, 'toys', true), 'tlang' => fn() => g18_tlang_set($pu, 'sex'), 'abgleich' => fn() => g18s_optin_set($pu, $O, true),
    'resume' => fn() => g18r_app_do($pu, 'resume', []), 'accept' => fn() => g18r_app_do($pu, 'accept', []), 'create' => fn() => g18r_app_do($pu, 'create', []), 'strip' => fn() => strip_optin_set($pu, true),
    'chat' => fn() => ch18_optin_set($pu, true), 'nsfw' => fn() => acc18_set_nsfw($pu, true), 'optout' => fn() => g18_optin_set($pu, false), 'revoke' => fn() => g18_consent_set($pu, 'remote', false), 'gwf' => fn() => gwf_share_set($pu, 'comm', true, true)] as $k => $fn) { try { $fn(); $soft[] = $k; } catch (Throwable $e) { /* erwartet */ } }
t(!$soft && $st() === $before, 'Module lehnen Einschalten und endgültiges Löschen in der Vorschau selbst ab' . ($soft ? ' – durch: ' . implode(', ', $soft) : ''));
// ausschalten / zurücknehmen / stoppen
$ok = function (array $r): bool { return $r[0] < 400; };
foreach ([['act' => 'g18_revoke', 's' => 'remote'], ['act' => 'g18_optout']] as $f) {   // löschen endgültig: gesperrt, als Hinweisseite mit „Vorschau beenden“
    $r = $post('/g18.php', $f);
    t($blocked($r) && str_contains($r[1], VO_MSG_REVOKE) && substr_count($r[1], 'value="preview_end"') === 1 && $st() === $before, "Vorschau: {$f['act']} gesperrt mit Hinweis ({$r[0]})");
}
$r = $post('/g18.php', ['act' => 'g18k_optin', 'on' => '0', 'peer' => $O]);
t($ok($r) && $cnt('g18_match_optin', 'a') === 0, "Vorschau: Abgleich aus ({$r[0]})");
$r = $post('/g18.php', ['act' => 'g18_tlang', 'v' => 'de']); t($ok($r), "Vorschau: Textfassung zurück ({$r[0]})");
$r = $post('/g18.php', ['act' => 'g18f_revoke', 'src' => 'comm']);
t($ok($r) && $cnt('gwf_share') === 0, "Vorschau: Beitrags-Freigabe zurücknehmen ({$r[0]})");
$r = $post('/g18api.php', ['act' => 'g18k_share_del', 'peer' => $O, 'kind' => 'freunde']);
t($r[0] === 200 && $cnt('g18_share', 'owner') === 0, "Vorschau: Profil-Freigabe zurücknehmen ({$r[0]})");
$seed();
$r = $post('/g18api.php', ['act' => 'r_end', 'id' => $gid]);
t($r[0] === 200 && $sql('SELECT status FROM g18_remote_grant WHERE id = ?', [$gid]) === 'beendet', "Vorschau: Fernsteuer-Freigabe beenden ({$r[0]} {$r[1]})");
$nx = nc_db(); $lid = str_repeat('cd', 10);
$nx->prepare('DELETE FROM toy_links WHERE id = ?')->execute([$lid]);
$nx->prepare("INSERT INTO toy_links (id, owner, partner, status, safeword, created, expires) VALUES (?, ?, ?, 'active', 'geheimwort', ?, ?)")->execute([$lid, $vv, $vid, $now, $now + 3600]);
$ls = function () use ($nx, $lid) { $st = $nx->prepare('SELECT status FROM toy_links WHERE id = ?'); $st->execute([$lid]); $v = $st->fetchColumn(); $st->closeCursor(); return $v; };
$r = $post('/g18api.php', ['act' => 'r_app_do', 'do' => 'pause', 'id' => $lid]);
t($r[0] === 200 && $ls() === 'paused' && !str_contains($r[1], 'geheimwort') && !str_contains($r[1], 'safeword'), "Vorschau: App-Link pausieren, Antwort ohne 18+-Angaben ({$r[0]} {$r[1]})");
$r = $post('/g18api.php', ['act' => 'r_app_do', 'do' => 'end', 'id' => $lid]);
t($r[0] === 200 && $ls() === 'ended' && !str_contains($r[1], 'geheimwort'), "Vorschau: App-Link beenden ({$r[0]} {$r[1]})");
$r = $post('/g18api.php', ['act' => 'r_app_do', 'do' => 'stop', 'target' => 'self']);
t($r[0] !== 403 && !str_contains($r[1], VO_MSG) && !str_contains($r[1], 'Ansicht als Rolle'), "Vorschau: Stopp erreicht das Spielzeug-Modul ({$r[0]} {$r[1]})");
$r = $post('/strip.php', ['act' => 'strip_optout']);
t($ok($r) && $cnt('strip_optin') === 0, "Vorschau: GhostStrip-Freigabe zurücknehmen ({$r[0]})");
$r = $post('/chat18.php', ['action' => 'leave']);
t($r[0] === 200 && $cnt('chat18_optin') === 0, "Vorschau: 18+-Räume verlassen ({$r[0]})");
$r = $post('/me.php', ['action' => 'age18_nsfw', 'on' => '0']);
t($ok($r) && (int)$sql('SELECT nsfw_on FROM age_manual_acc WHERE user_id = ?', [$V]) === 0, "Vorschau: NSFW ausschalten ({$r[0]})");
$nxSrc(''); [$c, $b] = $http('/me.php?tab=age', null, 'jV'); $nxSrc('web');
t(preg_match('~<button[^>]*disabled[^>]*>NSFW einschalten~', $b) === 1, 'Vorschau: „NSFW einschalten“ ist ausgegraut');
$seed();
$r = $post('/daten18.php', ['action' => 'g18f_revoke']);
t($r[0] === 200 && $cnt('strip_optin') === 0 && $cnt('gwf_share') === 0, "Vorschau: daten18 Freigaben zurücknehmen ({$r[0]})");
$seed();
$r = $post('/auszeit18.php', ['action' => 'g18f_revoke']);
t($ok($r) && $cnt('strip_optin') === 0 && $cnt('gwf_share') === 0, "Vorschau: auszeit18 Freigaben zurücknehmen ({$r[0]})");
$r = $post('/daten18.php', ['action' => A94_ON]);
require_once $root . '/inc/modules/age18acc.php';
t($r[0] === 200 && str_contains($r[1], 'Privat ist an'), "Vorschau: Ein-Klick-Privat ({$r[0]})");
$key = wa_create($V, 'VO', ['profile']); $kid = (int)$sql('SELECT MAX(id) FROM api_keys WHERE user_id = ?', [$V]);
$r = $post('/api.php', ['action' => 'key_revoke', 'id' => $kid]);
t($r[0] === 200 && str_contains($r[1], 'Schlüssel widerrufen'), "Vorschau: API-Schlüssel widerrufen ({$r[0]})");
$run("INSERT INTO mail_app_pw (user_id, name, pw_hash, kind, created) VALUES (?, 'VO', 'x', 'app', ?)", [$V, $now]); $pid = (int)$sql('SELECT MAX(id) FROM mail_app_pw WHERE user_id = ?', [$V]);
$r = $post('/postfach.php', ['action' => 'apppw_revoke', 'id' => $pid]);
t($ok($r) && $sql('SELECT revoked_at FROM mail_app_pw WHERE id = ?', [$pid]) !== null, "Vorschau: App-Passwort widerrufen ({$r[0]})");
$r = $post('/discord.php', ['act' => 'nsfw_off']);
t($r[0] === 200 && str_contains($r[1], '18+ im Bot ist aus'), "Vorschau: 18+-Not-Aus für den Bot ({$r[0]} " . substr($r[1], 0, 120) . ')');
$r = $http('/medien.php', ['act' => 'mode_set', 'mode' => 'sfw'], 'jV'); t($r[0] === 200, "Vorschau: Medien auf SFW ({$r[0]})");
$seed(); $http('/__preview?rid=0', null, 'jV');
$r = $post('/g18.php', ['act' => 'g18_revoke', 's' => 'remote']);
t($ok($r) && $sql("SELECT COUNT(*) FROM g18_consent WHERE user_id = ? AND feature = 'remote'", [$V]) == 0, "ohne Vorschau: Einwilligung widerrufen ({$r[0]})");
$r = $post('/g18.php', ['act' => 'g18_optout']);
t($ok($r) && $cnt('g18_optin') === 0 && $cnt('g18_consent') === 0, "ohne Vorschau: Ghost18 ausschalten ({$r[0]})");
$js = $src('assets/js/g18.js');
t(str_contains($js, "window.addEventListener('submit'") && str_contains($js, 'endgültig gelöscht') && str_contains($js, 'window.confirm(q)'), 'Rückfrage vor endgültigem Löschen steht in g18.js');

// ---------------------------------------------------------------- A1: kein Ticket/keine Einrichtung für andere Dienste
require_once $root . '/inc/modules/botsso.php';
botsso_new_secret(); set_setting('botsso_url', 'http://127.0.0.1:1');
$run('UPDATE users SET discord_id = ? WHERE id = ?', ['123456789012345678', $V]);
set_setting('mail_domain', 'example.org'); set_setting('mailprog_on', '1');   // Einrichtungs-Profil braucht das Postfach
$http('/__login?uid=' . $V, null, 'jA');
[$c] = $http('/botdash.php?go=1', null, 'jA');
t($c === 302, "ohne Vorschau: botdash.php?go=1 stellt das Bot-Ticket aus ($c)");
[$c2, $b2] = $http('/mailconfig.php?t=apple', null, 'jA');
$http('/__preview?rid=' . $PV, null, 'jA');
[$c, $b] = $http('/botdash.php?go=1', null, 'jA');
t($c === 200 && str_contains($b, VO_MSG) && !str_contains($b, '/sso?t='), "Vorschau: botdash.php?go=1 ohne Ticket, nur Hinweis ($c)");
t($c2 === 200 && str_contains($b2, 'PayloadContent'), "ohne Vorschau: Einrichtungs-Profil wird geliefert ($c2)");
[$c, $b] = $http('/mailconfig.php?t=apple', null, 'jA');
t($c === 403 && !str_contains($b, 'PayloadContent'), "Vorschau: kein Einrichtungs-Profil ($c)");

// ---------------------------------------------------------------- A2: kein 18+ über das echte Konto, Stopp geht
require_once $root . '/inc/modules/nexusweb.php';
$http('/__login?uid=' . $V, null, 'jN');
$nxp = function (array $f) use ($http) { $r = $http('/nexus.php', $f, 'jN'); return $r + [2 => json_decode($r[1], true) ?: []]; };
$run('UPDATE age_manual_acc SET nsfw_on = 1 WHERE user_id = ?', [$V]);
require_once $root . '/inc/modules/botlink.php'; botlink_nsfw_set(true, user_load($V));   // der Not-Aus von oben gilt für alle – wieder aufheben
a94_private_person($V, false, 'web');   // oben eingeschaltet (Ein-Klick-Privat) bzw. ausgeschaltet (NSFW) – für die Kontrolle zurück
nx_db()->prepare("UPDATE nexus_accounts SET nsfw_on = 1, age_status = '18+', age_src = 'web', age_checked = ?, age_until = ? WHERE vrc_id = ?")->execute([time(), time() + 86400 * 30, $vv]);
$mark = 'VO18MARKE' . $tag;
$r = $nxp(['act' => 'nw_post', 'text' => $mark, 'rating' => 'nsfw']);
$pid18 = (int)($r[2]['post']['id'] ?? $r[2]['id'] ?? 0);
$me18 = $nxp(['act' => 'nw_me']);
t(!empty($me18[2]['nsfw']) && $pid18 > 0 && str_contains($nxp(['act' => 'nw_feed', 'rating' => 'nsfw'])[1], $mark), "ohne Vorschau: 18+ sichtbar (Kontrolle, {$r[0]})");
[$c] = $http('/regeln18.php', null, 'jN'); [$cd] = $http('/nexusdeck.php?info=1', null, 'jN');
t($c === 200 && $cd === 200, "ohne Vorschau: regeln18.php und nexusdeck.php offen ($c/$cd)");
$link = function (string $id) use ($nx, $vv, $vid, $now) {
    $nx->prepare('DELETE FROM toy_links WHERE id = ?')->execute([$id]);
    $nx->prepare("INSERT INTO toy_links (id, owner, partner, status, safeword, created, expires) VALUES (?, ?, ?, 'active', 'geheimwort', ?, ?)")->execute([$id, $vv, $vid, $now, $now + 3600]);
};
$link($lid);
$erpIn = fn(): bool => (bool)preg_match('/data-(tab|pane)="erp"|regeln18\.php|daten18\.php|nexus-(adult|toyweb)\.js/', $http('/nexus.php', null, 'jN')[1]);
t($erpIn(), 'nexus.php: 18+-Reiter im HTML mit offenem Tor (Kontrolle)');
nx_db()->prepare("UPDATE nexus_accounts SET age_status = '', age_until = 0 WHERE vrc_id = ?")->execute([$vv]);
$run('UPDATE age_manual_acc SET valid_until = 1 WHERE user_id = ?', [$V]);
$full = $http('/nexus.php', null, 'jN')[1];
t(str_contains($full, 'data-pane="community"') && !preg_match('/data-(tab|pane)="erp"|regeln18\.php|daten18\.php|nexus-(adult|toyweb)\.js/', $full), 'nexus.php: ohne Verified 18+ kein 18+-Reiter und kein 18+-Link im HTML');
$run('UPDATE age_manual_acc SET valid_until = ? WHERE user_id = ?', [time() + 86400 * 30, $V]);
nx_db()->prepare("UPDATE nexus_accounts SET age_status = '18+', age_until = ? WHERE vrc_id = ?")->execute([time() + 86400 * 30, $vv]);
botlink_nsfw_set(false, user_load($V)); t(!$erpIn(), 'nexus.php: bei Not-Aus kein 18+-Reiter im HTML'); botlink_nsfw_set(true, user_load($V));
$hint = fn(): string => preg_match('/id="(privat-an|eigene-daten)"[^\n]*href="daten18\.php"/', $http('/me.php?tab=age', null, 'jN')[1], $m) ? $m[1] : '';
t($hint() === '', 'me.php: offenes Tor – kein Zusatzhinweis');
a94_private_person($V, true, 'web');
t(!$erpIn() && $hint() === 'privat-an', 'Ein-Klick-Privat: Reiter weg, in „Mein Bereich“ bleibt der Weg zum Beenden');
t(a94_me_hint(['id' => $V, 'preview' => 1]) === '', 'Vorschau: kein Hinweis');
a94_private_person($V, false, 'web');
nx_db()->prepare("UPDATE nexus_accounts SET nsfw_on = 1, age_until = 1 WHERE vrc_id = ?")->execute([$vv]);
$run('UPDATE age_manual_acc SET valid_until = 1 WHERE user_id = ?', [$V]);
$favs = setting('nsfw_favs_' . $V, ''); set_setting('nsfw_favs_' . $V, '["x"]');
t($hint() === 'eigene-daten', 'Altersprüfung abgelaufen, eigene Daten vorhanden → Weg zu Export und Löschen');
set_setting('nsfw_favs_' . $V, '["x"]');
$run('DELETE FROM age_manual_acc WHERE user_id = ?', [$V]);
nx_db()->prepare("UPDATE nexus_accounts SET age_status = 'neu bestätigen', age_until = 0, age_old = '' WHERE vrc_id = ?")->execute([$vv]);
t($hint() === '', 'Altkonto „neu bestätigen“ ohne frühere Freigabe: kein Hinweis');
nx_db()->prepare("UPDATE nexus_accounts SET age_old = '18+' WHERE vrc_id = ?")->execute([$vv]);
t($hint() === 'eigene-daten', 'Altkonto mit früherer Freigabe: Weg bleibt');
set_setting('nsfw_favs_' . $V, (string)$favs);
t(a94_counts($O, '') !== [] && a94_me_hint(user_load($O)) === '', 'nie geprüftes Konto: kein Hinweis, auch wenn andere Einträge über es angelegt haben');
$run('UPDATE age_manual_acc SET valid_until = ?, nsfw_on = 1 WHERE user_id = ?', [time() + 86400 * 30, $V]);
nx_db()->prepare("UPDATE nexus_accounts SET nsfw_on = 1, age_status = '18+', age_until = ? WHERE vrc_id = ?")->execute([time() + 86400 * 30, $vv]);
$http('/__preview?rid=' . $PR, null, 'jN');
t(!$erpIn(), 'nexus.php: Vorschau ohne 18+-Reiter im HTML');
$r = $nxp(['act' => 'nw_me']);
t($r[0] === 200 && array_key_exists('nsfw', $r[2]) && empty($r[2]['nsfw']) && empty($r[2]['mod']['adult'] ?? null) && !str_contains($r[1], '"adult":true') && !str_contains($r[1], '"adult":1'), "Vorschau: nw_me ohne 18+ ({$r[0]})");
$leak = [];
foreach ([['act' => 'nw_feed', 'rating' => 'nsfw'], ['act' => 'nw_feed'], ['act' => 'nw_thread', 'id' => (string)$pid18], ['act' => 'nw_profile', 'id' => $vv], ['act' => 'nw_inbox'], ['act' => 'nw_trends'],
    ['act' => 'nxp_toy_status'], ['act' => 'nxp_toy_log', 'id' => $lid]] as $f) { $x = $nxp($f); if (str_contains($x[1], $mark) || str_contains($x[1], 'geheimwort')) $leak[] = $f['act']; }
t(!$leak, 'Vorschau: Leseabrufe zeigen nichts aus 18+' . ($leak ? ' – ' . implode(', ', $leak) : ''));
[$c, $b] = $http('/regeln18.php', null, 'jN'); [$cd] = $http('/nexusdeck.php?info=1', null, 'jN');
t($c === 403 && $cd === 403, "Vorschau: regeln18.php und nexusdeck.php zu ($c/$cd)");
$r = $nxp(['act' => 'nxp_toy_send', 'c' => 'stop', 'target' => 'self']);
t($r[0] !== 403 && !str_contains($r[1], '18+') && !str_contains($r[1], 'NSFW'), "Vorschau: Stopp erreicht das Spielzeug-Modul ({$r[0]} {$r[1]})");
$r = $nxp(['act' => 'nxp_toy_link', 'do' => 'pause', 'id' => $lid]);
t($r[0] === 200 && $ls() === 'paused' && array_keys($r[2]) === ['msg'], "Vorschau: Partner-Link pausieren, Antwort nur msg ({$r[0]} {$r[1]})");
$r = $nxp(['act' => 'nxp_toy_link', 'do' => 'end', 'id' => $lid]);
t($r[0] === 200 && $ls() === 'ended' && array_keys($r[2]) === ['msg'], "Vorschau: Partner-Link beenden, Antwort nur msg ({$r[0]} {$r[1]})");
$pwho = null; auth_start_session(user_load($V)); $_SESSION['auth']['preview'] = $PR; current_user(true);
$pwho = nxweb_who($V); $why = '';
try { nxp_toy_send($pwho, 'self', 'set', ['lv' => '1']); } catch (Throwable $e) { $why = $e->getMessage(); }
t(empty($pwho['_nsfw']) && $why !== '' && !v18_allowed(current_user()), 'Vorschau: alles außer Stopp verlangt weiter 18+');
unset($_SESSION['auth']['preview']); current_user(true);
t(v18_allowed(current_user()), 'ohne Vorschau: v18_allowed wie bisher');

// ---------------------------------------------------------------- Kleines: Not-Aus, daten18, changelog, Leiste
$http('/__login?uid=' . $V, null, 'jK'); $http('/__preview?rid=' . $PR, null, 'jK');   // PR hat discord.manage NICHT
$r = $http('/discord.php', ['act' => 'nsfw_off'], 'jK');
t($r[0] === 200 && str_contains($r[1], '18+ im Bot ist aus'), "Vorschau ohne das Recht in der Rolle: 18+-Not-Aus zählt nach dem echten Recht ({$r[0]})");
t($http('/discord.php', ['act' => 'nsfw_on'], 'jK')[0] === 403, 'Vorschau: „18+ wieder erlauben“ bleibt gesperrt');
$http('/__login?uid=' . $U, null, 'jK2'); $http('/__preview?rid=' . $PR, null, 'jK2');
t($http('/discord.php', ['act' => 'nsfw_off'], 'jK2', false)[0] === 403, 'ohne echtes Recht auch in der Vorschau kein Not-Aus');
[$c, $b] = $http('/daten18.php', null, 'jK');
$off = fn(string $label) => preg_match('~<button[^>]*disabled[^>]*>' . $label . '~', $b) === 1;
t(($c === 200 && $off('Exportieren') && $off('Endgültig löschen') && $off('Speichern') && !$off('Jetzt privat')), "Vorschau: daten18 Speichern/Export/Löschen ausgegraut, Privat bedienbar ($c)");
@mkdir($tmp . '/data/cache', 0700, true);
file_put_contents($tmp . '/data/cache/changelog_releases.json', json_encode([['v' => '99.0.0', 'date' => '', 'body' => '', 'url' => '', 'assets' => [], 'pre' => false]]));
$run('DELETE FROM user_kv WHERE user_id = ? AND pkey = ?', [$V, 'cl_seen']);
$seen = fn() => $sql('SELECT value FROM user_kv WHERE user_id = ? AND pkey = ?', [$V, 'cl_seen']);
[$c] = $http('/changelog.php', null, 'jK');
t($c === 200 && $seen() === null, "Vorschau: changelog merkt sich nichts ($c)");
$http('/__preview?rid=0', null, 'jK'); $http('/changelog.php', null, 'jK');
t($seen() === '99.0.0', 'ohne Vorschau: changelog „gesehen“ wie bisher');

// „Vorschau beenden“ auf jeder Seite – genau einmal
$http('/__login?uid=' . $U, null, 'jL'); $http('/__preview?rid=' . $PR, null, 'jL');
$miss = []; $double = []; $seenPages = 0;
foreach (glob($root . '/*.php') as $f) {
    $p = basename($f);
    // ohne Web-Sitzung (lesen sie nie, dort wirkt keine Rolle): Status, Offline-Seite, Matrix-Erweiterung
    if (in_array($p, ['admin.php', 'status.php', 'offline.php', 'ghostext.php'], true)) continue;
    [$c, $b] = $http('/' . $p, null, 'jL');
    if ($c === 404 || stripos($b, '<body') === false || stripos(ltrim($b), '<') !== 0) continue;
    $seenPages++;
    $k = substr_count($b, 'value="preview_end"');
    if ($k < 1) $miss[] = "$p($c)"; if ($k > 1) $double[] = "$p($c)";
}
t($seenPages > 30 && !$miss && !$double, "„Vorschau beenden“ auf allen $seenPages HTML-Seiten genau einmal" . ($miss ? ' – fehlt: ' . implode(' ', $miss) : '') . ($double ? ' – doppelt: ' . implode(' ', $double) : ''));
$r = $http('/me.php', ['action' => 'profile'], 'jL', false);
t($r[0] === 403 && substr_count($r[1], 'value="preview_end"') === 1, "Hinweisseite der Sperre hat „Vorschau beenden“ ({$r[0]})");
set_setting('maintenance', '1');
[$c, $b] = $http('/community.php', null, 'jL');
t($c === 503 && substr_count($b, 'value="preview_end"') === 1, "Wartungsseite hat „Vorschau beenden“ ($c)");
[$c] = $http('/admin.php', ['action' => 'preview_end'], 'jL');
[$c2, $b] = $http('/me.php', null, 'jL');
t($c < 400 && !str_contains($b, 'value="preview_end"'), "Vorschau in der Wartung beendet, danach keine Leiste ($c/$c2)");
set_setting('maintenance', '0');

// ---------------------------------------------------------------- Schreiben beim bloßen Ansehen (Postfach, Spielzeug-Takt)
require_once $root . '/inc/modules/inbox.php';
$http('/__login?uid=' . $U, null, 'jM'); $http('/postfach.php', null, 'jM');
site_db()->prepare("INSERT INTO inbox_mail (user_id, subject, from_addr, received) VALUES (?, 'VO', 'a@example.org', ?)")->execute([$U, time()]);
$mail = (int)site_db()->lastInsertId();
$read = function () use ($mail) { $st = site_db()->prepare('SELECT read_at FROM inbox_mail WHERE id = ?'); $st->execute([$mail]); $v = $st->fetchColumn(); $st->closeCursor(); return $v; };
$http('/__preview?rid=' . $PR, null, 'jM');
[$c] = $http('/postfach.php?box=mein&id=' . $mail, null, 'jM');
t($c < 500 && !$read(), "Vorschau: Mail öffnen setzt keine gelesen-Marke ($c)");
$http('/__preview?rid=0', null, 'jM'); [$c] = $http('/postfach.php?box=mein&id=' . $mail, null, 'jM');
t((bool)$read(), "ohne Vorschau: gelesen-Marke wie bisher ($c)");
$http('/__login?uid=' . $U, null, 'jW'); $http('/__preview?rid=' . $PR, null, 'jW');
$beat = function () use ($http, $wport, $tmp) { $ch = curl_init('http://127.0.0.1:' . $wport . '/g18api.php?act=toys_beat&s=toys'); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_COOKIEFILE => $tmp . '/jW', CURLOPT_HTTPHEADER => array_merge(test_csrf_hdr($tmp . '/jW'), ['Origin: http://127.0.0.1:' . $wport])]); $r = (string)curl_exec($ch); return [(int)curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode($r, true)]; };
$s0 = $snap(); [$c, $j] = $beat();
t($c === 403 && ($j['why'] ?? '') === 'vorschau' && empty($j['ok']), "Vorschau: Spielzeug-Takt antwortet 403 „vorschau“ (Seite stoppt), nie ok ($c)");
t(!$diff($s0, $snap()), 'Vorschau: Spielzeug-Takt schreibt nichts');

// ---------------------------------------------------------------- stilles Schreiben beim Lesen (in diesem Lauf, mit Vorschau-Sitzung)
require_once $root . '/inc/modules/gcqueer.php';
auth_start_session(user_load($U));
$preview = function (bool $on) use ($PR): void { if ($on) $_SESSION['auth']['preview'] = $PR; else unset($_SESSION['auth']['preview']); current_user(true); };
$preview(true);
$mine = gid_who(current_user()); $old = 'gn_' . $U; $nx = nc_db(); $past = time() - 60; $lid = str_repeat('ab', 10);
$one = function (string $sql, array $a) use ($nx) { $st = $nx->prepare($sql); $st->execute($a); $v = $st->fetchColumn(); $st->closeCursor(); return $v; };
gq_db()->prepare('DELETE FROM gc_queer WHERE vrc_id IN (?, ?)')->execute([$old, $vid]);
gq_db()->prepare("INSERT INTO gc_queer (vrc_id, pronouns, consent_at, consent_ver, updated) VALUES (?, 'sie', 1, 'x', 1)")->execute([$old]);
cl2_schema();
$nx->prepare('INSERT INTO club_bans (club_id, vrc_id, until, created) VALUES (9999, ?, ?, 1)')->execute([$vid, $past]);
$nx->prepare("INSERT INTO toy_links (id, owner, partner, status, created, expires) VALUES (?, ?, ?, 'active', 1, ?)")->execute([$lid, $vid, $vid, $past]);
$link = fn() => nxp_link_row($lid);
t(vo_active() && gq_own($mine)['pronouns'] === 'sie' && $one('SELECT COUNT(*) FROM gc_queer WHERE vrc_id = ?', [$old]) == 1, 'Vorschau: freiwillige Angaben unter alter Kennung nur gelesen');
$l = $link(); t(nxp_link_state($l) === 'expired' && $link()['status'] === 'active', 'Vorschau: abgelaufener Spielzeug-Link nur im Rückgabewert');
t(cl2_ban(9999, $vid) === null && $one('SELECT COUNT(*) FROM club_bans WHERE club_id = ?', [9999]) == 1, 'Vorschau: abgelaufene Club-Sperre bleibt liegen');
$preview(false);
gq_own($mine); $l = $link(); nxp_link_state($l); cl2_ban(9999, $vid);
t($one('SELECT COUNT(*) FROM gc_queer WHERE vrc_id = ?', [$old]) == 0 && $link()['status'] === 'expired' && $one('SELECT COUNT(*) FROM club_bans WHERE club_id = ?', [9999]) == 0, 'ohne Vorschau wird wie bisher aufgeräumt');

[, $h] = $http('/community.php', null, 'jU');
t(str_contains($h, 'Ansicht als Rolle: nur ansehen'), 'Hinweis „nur ansehen“ oben');

// Beenden der Vorschau und danach wieder normal schreiben; Abmelden in der Vorschau
[$c] = $http('/admin.php', ['action' => 'preview_end'], 'jU');
[$c, $b] = $http('/community.php', ['act' => 'save', 'id' => (string)$postId, 'on' => '1'], 'jU');
t($c === 200, 'Vorschau beendet (admin.php) → Schreiben geht wieder');
[$c] = $http('/admin.php', ['action' => 'logout'], 'jG');
[$c2] = $http('/community.php', ['act' => 'me'], 'jG');
t($c < 400 && in_array($c2, [302, 403], true), 'Abmelden geht in der Vorschau');

// ---------------------------------------------------------------- 4. übrige Mitglieder-Seiten: jede PHP-Eingangsdatei mit POST-Verarbeitung
// web = Web-Sitzung, Sperre greift in current_user() · offen = VO_EXEMPT · ohne = keine Web-Sitzung (Token, Signatur, E-Mail-Link)
// unsichtbar = gibt es für alle außer der Besitzerin nicht (auch in der Vorschau): Antwort wie eine fehlende Adresse, nichts geschrieben
$klass = [
    'web' => $words('1linkseite 2VRchat Roadmap alter18 antrag api assets auszeit18 auth-telegram avatar avatarbasen botdash budget calendar chat18
        bahn chatadmin-gate gchat-gate collab community labels contests countdown creator creatorboard d2nexus darkroom-gate dashboard daten18 dev discord event feed
        feedback furhub g18 g18api gamehub ghostmovie ghostsearch l linkcheck links live mailconfig market mcpconn me medien moderation newsletter nexus nexusacct nexuswarn
        nsfw oauth page pcbau planer pma poster postfach showcase socialbot spaces strip themes tutorials u uebersetzen uebersetzer upload webauthn widgets'),
    'unsichtbar' => $words('loona ghostsky atproto-cb'),
    'offen' => $words('admin preview session sperre konto-zurueck passwort-neu'),
    'ohne' => $words('adminapi ap bann client d2auth d2chat fed freigabe-ablage g18live gchatapi ghostext kofi mailauth nexusalbum nexuschat nexusclubs nexuscomm
        nexuslic nexuspulse nexuswiki p toyrelay twitchext'),
];
$entries = [];
foreach (glob($root . '/*.php') as $f) if (preg_match("~\\\$_POST|\\\$_REQUEST|\\\$_FILES|php://input|'POST'|guard_post|hub_handle_post~", (string)file_get_contents($f))) $entries[] = basename($f, '.php');
$known = array_merge(...array_values($klass));
t(count($entries) > 80 && !($new = array_diff($entries, $known)), 'jede PHP-Eingangsdatei mit POST ist eingeordnet (' . count($entries) . ')' . (empty($new) ? '' : ' – NEU: ' . implode(', ', $new)));
t(!array_diff($klass['offen'], array_map(fn($p) => basename($p, '.php'), VO_EXEMPT)) && count(VO_EXEMPT) === count($klass['offen']), 'ausgenommen sind genau die geführten Seiten');
$noGate = array_filter($klass['web'], fn($p) => !preg_match('~current_user\(|guard_post\(|require_permission\(|require_login\(|is_logged_in\(|\bcan\(|hub_handle_post\(|con_require_access\(~', $src("$p.php")) && $p !== 'nsfw');
t(!$noGate, 'jede Web-Seite fragt die Sitzung ab (sonst griffe die Sperre nicht)' . ($noGate ? ' – ' . implode(', ', $noGate) : ''));

// jede Web-Seite einmal mit einem POST in der Vorschau: abgewiesen, nichts geändert
$http('/__login?uid=' . $U, null, 'jB');
foreach ($klass['web'] as $p) $http("/$p.php", null, 'jB');   // Aufwärmen ohne Vorschau (Tabellen)
$http('/__preview?rid=' . $PR, null, 'jB');
$before = $snap(); $passed = [];
foreach ($klass['web'] as $p) {
    $r = $http("/$p.php" . (['avatar' => '?do=report', 'webauthn' => '?a=reg_finish'][$p] ?? ''), ['act' => 'zzz', 'action' => 'zzz', 'do' => 'zzz', 'id' => '1', 'name' => 'x', 'text' => 'x', 'status' => 'going'], 'jB');
    if (!$blocked($r)) $passed[$p] = $r[0];
}
$html = []; // wie ein Formular im Browser (ohne JSON): Hinweisseite, kein Absturz beim frühen Laden
foreach ($klass['web'] as $p) { [$c] = $http("/$p.php", ['zzz' => '1', '_csrf' => ''], 'jB', false); if ($c >= 500 || $c === 0) $html[] = "$p($c)"; }
t(!$html, 'Formular-POST auf jeder Web-Seite ohne Serverfehler' . ($html ? ' – ' . implode(' ', $html) : ''));
t(!$passed, 'jede Web-Seite weist den POST ab (vor jedem Seitencode)' . ($passed ? ' – durch: ' . json_encode($passed) : ''));
$da = array_filter($klass['unsichtbar'], fn($p) => $http("/$p.php", ['aktion' => 'sichtbar', 'wert' => '1'], 'jB', false)[0] !== 404);
t(!$da, 'unsichtbare Seiten: POST in der Vorschau wie bei einer fehlenden Adresse' . ($da ? ' – ' . implode(' ', $da) : ''));
$d = $diff($before, $snap());
t(!$d, 'dabei ändert sich nichts in der Datenbank' . ($d ? ' – ' . implode(', ', $d) : ''));

// Freigaben: was den Schutz erhöht oder nur die eigene Anmeldung/Darstellung betrifft – und das Gegenstück dazu gesperrt
$rules = [['me.php', ['action' => 'look'], ['action' => 'profile']], ['me.php', ['action' => 'sitetheme'], ['action' => 'delete']],
    ['me.php', ['action' => 'age18_nsfw', 'on' => '0'], ['action' => 'age18_nsfw', 'on' => '1']], ['me.php', ['action' => 'priv', 'do' => 'sessions_others'], ['action' => 'priv', 'do' => 'rooms_delete']],
    ['me.php', ['action' => 'priv', 'do' => 'dc_sync_off'], ['action' => 'priv', 'do' => 'dc_sync_on']], ['me.php', ['action' => 'newsletter', 'do' => 'off'], ['action' => 'newsletter', 'do' => 'on']],
    ['daten18.php', ['action' => A94_ON], ['action' => 'private_off']], ['daten18.php', ['action' => 'g18f_revoke'], ['action' => 'delete']],
    ['auszeit18.php', ['action' => 'g18f_revoke'], ['action' => 'open']], ['g18.php', ['act' => 'g18_tg_end'], ['act' => 'g18_optout']],
    ['g18.php', ['act' => 'g18f_revoke'], ['act' => 'g18_revoke']], ['g18.php', ['act' => 'g18k_optin', 'on' => '0'], ['act' => 'g18k_optin', 'on' => '1']],
    ['g18api.php', ['act' => 'g18k_share_del'], ['act' => 'g18k_share_put']], ['g18api.php', ['act' => 'r_app_do', 'do' => 'stop'], ['act' => 'r_app_do', 'do' => 'accept']],
    ['strip.php', ['act' => 'optout'], ['act' => 'optin']], ['chat18.php', ['action' => 'leave'], ['action' => 'join']], ['alter18.php', ['action' => 'withdraw'], ['action' => 'submit']],
    ['discord.php', ['act' => 'nsfw_off'], ['act' => 'nsfw_on']], ['postfach.php', ['action' => 'apppw_revoke'], ['action' => 'apppw_create']], ['api.php', ['action' => 'key_revoke'], ['action' => 'key_create']],
    ['newsletter.php', ['do' => 'off'], ['email' => 'a@example.org', 'consent' => '1']], ['medien.php', ['act' => 'mode_set', 'mode' => 'sfw'], ['act' => 'mode_set', 'mode' => 'nsfw']],
    ['widgets.php', ['act' => 'render'], ['act' => 'add']], ['feed.php', ['act' => 'items'], ['act' => 'mark_all']]];
$bad = [];
foreach ($rules as [$p, $yes, $no]) {
    if (!vo_allowed($p, '', $yes, [])) $bad[] = "$p soll gehen " . json_encode($yes);
    if (vo_allowed($p, '', $no, [])) $bad[] = "$p soll gesperrt sein " . json_encode($no);
}
t(!$bad, 'Freigaben und Gegenstücke' . ($bad ? ' – ' . implode('; ', $bad) : ''));
// Die Sperre liest dieselben Felder wie die Seite: zweites Feld lenkt nicht ab
t(!vo_allowed('widgets.php', 'render', ['widget' => 'x'], ['act' => 'add']) && !vo_allowed('widgets.php', 'render', ['act' => 'add'], ['act' => 'render'])
    && !vo_allowed('auszeit18.php', '', ['action' => 'open'], []) && !vo_allowed('auszeit18.php', '', ['action' => 'g18f_revoke'], ['a' => 'zzz']) && vo_allowed('auszeit18.php', '', [], ['a' => 'lock'])
    && !vo_allowed('newsletter.php', '', ['do' => 'off'], ['c' => 'tok']) && !vo_allowed('furhub.php', 'stats', ['hub_action' => 'add_link']) && !vo_allowed('me.php', 'look', ['action' => 'delete', 'act' => 'look'], []), 'kein Ablenken mit einem zweiten Feld');
// echte Seiten: eine Freigabe kommt durch die Sperre
$stuck = [];
foreach (['me.php' => ['action' => 'look'], 'daten18.php' => ['action' => A94_ON], 'discord.php' => ['act' => 'nsfw_off'], 'chat18.php' => ['action' => 'leave'], 'feed.php' => ['act' => 'sources']] as $p => $f)
    if (str_contains($http('/' . $p, $f, 'jB')[1], 'Nur ansehen') || str_contains($http('/' . $p, $f, 'jB')[1], VO_MSG . '"}')) $stuck[] = $p;
t(!$stuck, 'Freigaben erreichen die Seite' . ($stuck ? ' – ' . implode(', ', $stuck) : ''));

// ---------------------------------------------------------------- Vorschau-Rolle wird während der Vorschau gelöscht
$D = auth_create('vod' . $tag, 'Test-Passwort-123!', $PR, 'VO Weg');
$sidOf = function (string $jar) use ($tmp): string { foreach ((array)@file($tmp . '/' . $jar) as $l) { $p = explode("\t", trim((string)$l)); if (count($p) >= 7 && str_contains($p[5], 'GHOSTNODE')) return $p[6]; } return ''; };
$gone = function (string $jar) use ($http, $db, $role, $D): void {
    $rid = $role('VOWEG' . bin2hex(random_bytes(3)));
    $http('/__login?uid=' . $D, null, $jar); $http('/__preview?rid=' . $rid, null, $jar);
    $db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$rid]); $db->prepare('DELETE FROM roles WHERE id = ?')->execute([$rid]);
};
$stale = function (string $path, array $post, string $token) use ($wport, $tmp): array {   // Formular von vorher: altes CSRF-Token, aktuelles Cookie
    $ch = curl_init('http://127.0.0.1:' . $wport . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HTTPHEADER => ['Origin: http://127.0.0.1:' . $wport, 'Accept: application/json', 'X-CSRF-Token: ' . $token],
        CURLOPT_COOKIEFILE => $tmp . '/jD', CURLOPT_COOKIEJAR => $tmp . '/jD', CURLOPT_PROXY => '', CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $r = (string)curl_exec($ch); $c = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); unset($ch);
    return [$c, $r];
};
$data = fn(array $a) => array_values(array_filter($diff($a, $snap()), fn($k) => !str_ends_with($k, 'event_log')));   // die Ablehnung selbst wird protokolliert
$goneMsg = fn(array $r) => $r[0] === 403 && str_contains((string)(json_decode($r[1], true)['error'] ?? ''), 'gelöscht');
$gone('jD'); $old = csrf_token_for($sidOf('jD')); $before = $snap();
$r = $http('/me.php', ['action' => 'profile', 'display_name' => 'durch die Lücke'], 'jD');
t($goneMsg($r) && !$diff($before, $snap()), "Rolle gelöscht: die nächste Änderung wird noch abgelehnt, nichts gespeichert ({$r[0]})");
$r = $stale('/me.php', ['action' => 'look'], $old);
t($r[0] === 403 && !$data($before), "Formular aus der Vorschau (altes Token) schreibt nicht ({$r[0]})");
$r = $http('/dashboard.php', null, 'jD');
t($r[0] === 200 && !str_contains($r[1], 'sb-preview'), "danach: Vorschau beendet, keine Leiste ({$r[0]})");
$gone('jD'); $old = csrf_token_for($sidOf('jD')); $new0 = $sidOf('jD');
$r = $http('/dashboard.php', null, 'jD');
t($r[0] === 200 && $sidOf('jD') !== '' && $sidOf('jD') !== $new0, "Rolle gelöscht: Seitenaufruf beendet die Markierung und gibt eine neue Sitzungs-ID ({$r[0]})");
$before = $snap();
$r = $stale('/me.php', ['action' => 'profile', 'display_name' => 'alt'], $old);
t($r[0] === 403 && !$data($before), "nach dem Seitenaufruf: altes Formular abgelehnt ({$r[0]})");
$r = $http('/dashboard.php', null, 'jD');
t($r[0] === 200 && !str_contains($r[1], 'sb-preview') && !str_contains($r[1], '(gelöscht)'), 'weiter angemeldet, ohne Vorschau');
$gone('jD');
$r = $http('/admin.php', ['action' => 'role_delete', 'id' => '999999'], 'jD');
t($r[0] === 403 && str_contains($r[1], 'gelöscht'), "Zentrale: erste Aktion nach dem Löschen abgelehnt ({$r[0]})");
$gone('jD');
$r = $http('/discord.php', ['act' => 'nsfw_off'], 'jD');
t($r[0] !== 403 || !str_contains($r[1], 'gelöscht'), "Rolle gelöscht: Schutz-Aktionen (Not-Aus) werden nicht abgewiesen ({$r[0]})");
set_setting('discord_nsfw_off', '');
$gone('jD');
$r = $http('/admin.php', ['action' => 'preview_end'], 'jD', false);
t($r[0] < 400, "Rolle gelöscht: „Vorschau beenden“ geht ({$r[0]})");
auth_start_session(user_load($D)); $_SESSION['auth']['preview'] = 999999; $cu = current_user(true);
t(!empty($cu['preview']['gone']) && !array_diff($cu['permissions'], user_load($D)['permissions']), 'in dieser Anfrage: nur ansehen, nie mehr Rechte als das echte Konto');
unset($_SESSION['auth']['preview']); current_user(true);

echo "\n$n Prüfungen, $fails Fehler\n"; exit($fails ? 1 : 0);
