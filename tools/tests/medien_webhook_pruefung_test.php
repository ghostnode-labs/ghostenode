<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia-Webhooks: Nachprüfung (Schutz-Filter, Ziele, Protokoll, Warteschlange, Bremsen). Attrappe statt Discord, Bilder-Seiten und Bot –
 * nie echte Adressen oder Netz. Je Punkt eigene Prüfungen; ein Absturz einer Prüfung zählt nur für sie.
 *   php tools/tests/medien_webhook_pruefung_test.php   ·   php tools/ci/my.php tools/tests/medien_webhook_pruefung_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnwhp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
touch(SV_SUPERUSERS_FILE);
$_SERVER['REMOTE_ADDR'] = '198.51.100.23';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/vrchat.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien_webhook.php';
require_once __DIR__ . '/_2fa.php';
test_2fa_boot($tmp);
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function check(string $name, callable $f): void { try { t((bool)$f(), $name); } catch (Throwable $e) { t(false, $name . ' – ' . get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 120)); } }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (NsfwError $e) { return $e->getMessage() ?: 'Fehler'; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));

$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('wpo' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['WP' . $tag]); $r18 = (int)$db->lastInsertId();
foreach (['nsfw.browse', 'media.browse'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r18, $p]);
$F = auth_create('wpf' . $tag, 'Test-Passwort-123!', $r18, 'Frieda');
$vid = 'usr_' . substr(md5('wp' . $F), 0, 8) . '-1111-2222-3333-444444444444';
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$F, $vid, 'VR', '', time()]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'VR', ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, time(), time(), time(), time() + 86400]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
set_setting('nsfw_age_' . $F, date('c'));
set_setting('discord_nsfw_off', '');
// die Besitzerin: eigener NSFW-Schalter an (für die Bestätigung der eigenen Dateien)
$ov = 'usr_' . substr(md5('wp' . $oid), 0, 8) . '-1111-2222-3333-444444444444';
vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$oid, $ov, 'VO', '', time()]);
nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, 'VO', ?, ?, '18+', ?, ?, 1, 0)")->execute([$ov, time(), time(), time(), time() + 86400 * 30]);
nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$ov]);
set_setting('nsfw_age_' . $oid, date('c'));
$u = fn(int $id) => user_load($id);
uperm_grant($u($oid), $F, 'grauzone.gruppe', null, '', ['via' => 'web']);   // Grauzone: für andere nur mit Grauzonen-Gruppe
uperm_grant($u($oid), $F, 'media.webhook', null, '', ['via' => 'web']);
$uF = $u($F);

// ---------- Attrappe
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$png = (function () { $i = imagecreatetruecolor(20, 20); ob_start(); imagepng($i); return (string)ob_get_clean(); })();
$S = 'https://static1.e621.net/data/';
$posts = [];   // Nummer => tags (flach oder Gruppen), rating
$sent = []; $post = null; $channel = '900000000000004321'; $onImage = null;
$GLOBALS['__net_http'] = function (string $m, string $url, string $ip, array $hd, string $b) use (&$posts, &$sent, &$post, &$channel, &$onImage, $png, $S) {
    $host = (string)parse_url($url, PHP_URL_HOST);
    if (str_ends_with($host, 'discord.com')) {
        if ($m === 'GET') return ['code' => 200, 'headers' => [], 'body' => json_encode(['channel_id' => $channel, 'guild_id' => '800000000000000001'])];
        $sent[] = ['url' => $url, 'body' => $b];
        return $post !== null ? ($post)($url) : ['code' => 200, 'headers' => [], 'body' => '{}'];
    }
    if (str_contains($url, '/posts.json')) {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $list = [];
        if (preg_match('/(?:^| )id:(\d+)/', (string)($q['tags'] ?? ''), $mm) && isset($posts[$mm[1]])) {
            [$tags, $rating] = $posts[$mm[1]];
            $list[] = ['id' => (int)$mm[1], 'rating' => $rating, 'tags' => $tags, 'flags' => ['deleted' => false], 'stats' => ['score' => ['total' => 1], 'fav_count' => 0], 'sources' => [],
                'files' => ['meta' => ['ext' => 'png'], 'original' => ['url' => $S . $mm[1] . '.png', 'width' => 20, 'height' => 20], 'sample' => ['jpg' => $S . 's.jpg'], 'preview' => ['jpg' => $S . 'p.jpg'], 'video' => ['has' => false]]];
        }
        return ['code' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => json_encode($list)];
    }
    if ($onImage !== null) { $f = $onImage; $onImage = null; $f(); }
    if (str_ends_with($url, '.png')) return ['code' => 200, 'headers' => ['content-type' => 'image/png'], 'body' => $png];
    return ['code' => 404, 'headers' => [], 'body' => ''];
};
$clock = time(); $GLOBALS['__mwh_now'] = $clock;
$tick = function (int $s = 61) use (&$clock) { $clock += $s; $GLOBALS['__mwh_now'] = $clock; };
$np = function () { try { site_db()->exec("DELETE FROM mwh_rate WHERE k LIKE 'p%'"); } catch (Throwable $e) { /* ohne Tabelle */ } };
$tok = fn(string $c) => str_repeat($c, 68);
$url = fn(string $id, string $c = 'a') => 'https://discord.com/api/webhooks/' . str_repeat($id, 18) . '/' . $tok($c);
$save = function (array $in) use ($uF, $np) { $np(); return mwh_save($uF, $in + ['aktiv' => 1], true); };
$hook = function (string $name, string $area, string $u_, array $more = []) use ($save, $db, $F) {
    $save(['name' => $name, 'url' => $u_, 'bereich' => $area] + ($area === 'nsfw' ? ['alter_ok' => 1] : []) + $more);
    $q = $db->prepare('SELECT MAX(id) FROM mwh_hooks WHERE user_id = ?'); $q->execute([$F]); return (int)$q->fetchColumn();
};
$fresh = function () use ($db, &$sent, &$post, $tick) { foreach (['mwh_items', 'mwh_jobs', 'mwh_log'] as $t) $db->exec("DELETE FROM $t"); try { $db->exec('DELETE FROM mwh_rate'); $db->exec('UPDATE mwh_hooks SET aktiv = 1, fehler = \'\''); } catch (Throwable $e) {} try { $db->exec("UPDATE mwh_hooks SET sperre = 0, takte = ''"); } catch (Throwable $e) {} $sent = []; $post = null; $tick(3600); };
$mk = fn(string $p, int $id, array $tags, string $rr = 's') => ['key' => "$p:$id", 'provider' => $p, 'id' => (string)$id, 'url' => $S . $id . '.png', 'sample' => $S . 's.jpg', 'preview' => $S . 'p.jpg', 'ext' => 'png', 'video' => false,
    'rating' => $rr, 'rr' => $rr, 'tags' => $tags, 'artists' => [], 'page' => 'https://e926.net/posts/' . $id, 'title' => ''];
$beleg = fn(int $id, array $tags = ['wolf'], string $p = 'e926') => mwh_issue($mk($p, $id, $tags), $F, true)['wh'] ?? '';
$send = function (array $tk, array $hk, array $x = []) use ($F, $u) { return mwh_enqueue($u($F), ['tokens' => json_encode($tk), 'hooks' => json_encode($hk), 'quelle' => 1] + $x, true); };
$items = fn(string $status) => (int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE status = '$status'")->fetchColumn();

$hS = $hook('Allgemein', 'sfw', $url('1'));
$hN = $hook('Zauberwald', 'nsfw', $url('2', 'b'));

// ---------- H2: ohne lesbare Schlagwörter nicht prüfbar; Gruppen-Format
$one = function (int $id, $tags, int $hk) use (&$posts, &$sent, $fresh, $send, $beleg) {
    $fresh(); $posts[$id] = [$tags, 's']; $send([$beleg($id)], [$hk]); mwh_run($GLOBALS['__F']); return count($sent);
};
$GLOBALS['__F'] = $F;
check('H2: leere Schlagwörter werden nie verschickt', fn() => $one(10, [], $hS) === 0 && $one(10, [], $hN) === 0);
check('H2: unlesbare Schlagwörter werden nie verschickt', fn() => $one(11, ['general' => [['x' => ['y' => ['z']]]]], $hS) === 0 && $one(11, [1, 2], $hS) === 0);
check('H2: Gruppen-Format wird gelesen (verbotenes Wort in einer Gruppe)', fn() => $one(12, ['general' => ['wolf'], 'character' => ['cub']], $hS) === 0 && $one(12, ['general' => ['wolf'], 'species' => ['loli']], $hN) === 0);
check('H2: Gruppen-Format mit harmlosen Wörtern geht durch', function () use (&$posts, &$sent, $fresh, $send, $beleg, $F, $hS) {
    $fresh(); $posts[13] = [['general' => ['wolf'], 'species' => ['canine']], 's']; $send([$beleg(13)], [$hS]); mwh_run($F);
    $p = mwh_refetch('e926', '13');
    return count($sent) === 1 && $p['tags'] === ['wolf', 'canine'];
});

// ---------- H4: je Schlagwort, auch in der Galerie
$bad = ['younger_male', 'cubs', 'ロリ', 'teenage', 'little_girl', '幼女', '小学生', 'schoolboy', 'kid_on_kid', 'female_cub', 'ageplay', 'l0li', 'school_girl', 'grade_schooler', 'elementary_schooler', 'schoolgirls', 'school-girl'];
check('H4: jedes Gegenbeispiel sperrt den Beitrag in der Galerie', function () use ($bad) {
    $left = array_values(array_filter($bad, fn($w) => nsfw_allowed(['tags' => ['wolf', nsfw_norm_tag($w)], 'rating' => 's', 'title' => ''], 'all')));
    if ($left) echo '      durchgelassen: ' . implode(' ', $left) . "\n";
    return !$left;
});
check('H4: und beim Versand', function () use ($bad, $mk) {
    foreach ($bad as $w) if (mwh_clean_post($mk('e926', 1, ['wolf', nsfw_norm_tag($w)]))) return false;
    return true;
});
check('H4: harmlose Wörter bleiben (kidney, young_adult, wolf, school_uniform)', fn() => nsfw_allowed(['tags' => ['kidney', 'young_adult', 'wolf', 'school_uniform', '1girl'], 'rating' => 's', 'title' => ''], 'all'));

// ---------- H3: Freitext und Absendername
check('H3: Freitext mit gesperrten Begriffen wird nicht eingereiht', function () use ($fresh, $send, $beleg, $hS, &$posts, $items) {
    $posts[20] = [['wolf'], 's'];
    foreach (['Bilder von 12-jährigen Schulmädchen', 'little girl', 'ロリ', 'she is 9 years old', 'ｌｏｌｉ', "lo\u{200B}li", 'school_girl'] as $text) {
        $fresh();
        if (err(fn() => $send([$beleg(20)], [$hS], ['text' => $text])) === '' || $items('neu') !== 0) { echo '      angenommen: ' . $text . "\n"; return false; }
    }
    return true;
});
check('H3: Absendername beim Speichern und vor dem Senden – auch für die Besitzerin', function () use ($save, $u, $oid, $np, $fresh, $send, $beleg, $hS, $db, &$posts, &$sent, $F) {
    if (err(fn() => $save(['id' => $hS, 'name' => 'Allgemein', 'bereich' => 'sfw', 'absender' => 'little girl'])) === '') return false;
    $np();
    if (err(fn() => mwh_save($u($oid), ['name' => 'o', 'url' => 'https://discord.com/api/webhooks/777777777777777777/' . str_repeat('o', 68), 'bereich' => 'sfw', 'aktiv' => 1, 'absender' => 'schoolboy'], true)) === '') return false;
    $fresh(); $posts[20] = [['wolf'], 's']; $send([$beleg(20)], [$hS]);
    $db->prepare('UPDATE mwh_hooks SET absender = ? WHERE id = ?')->execute(['schoolboy', $hS]);
    mwh_run($F);
    $db->prepare('UPDATE mwh_hooks SET absender = \'\' WHERE id = ?')->execute([$hS]);
    return $sent === [];
});
check('H3: eingereihter Text wird vor dem Senden erneut geprüft', function () use ($fresh, $send, $beleg, $hS, $db, &$posts, &$sent, $F) {
    $fresh(); $posts[20] = [['wolf'], 's']; $send([$beleg(20)], [$hS], ['text' => 'Hallo']);
    $db->exec("UPDATE mwh_jobs SET nachricht = 'kleine Schulmädchen'");
    mwh_run($F);
    return $sent === [];
});

// ---------- H5: waifu.im / waifu.pics
$wf = fn(string $p, array $tags) => ['key' => "$p:abc", 'provider' => $p, 'id' => 'abc', 'url' => 'https://i.waifu.pics/abc.png', 'sample' => 'https://i.waifu.pics/abc.png', 'preview' => 'https://i.waifu.pics/abc.png', 'ext' => 'png',
    'video' => false, 'rating' => 's', 'rr' => 'sfw', 'tags' => $tags, 'artists' => [], 'page' => 'https://evil.example/art/1', 'title' => ''];
if (!medien_sfw_url_ok('https://i.waifu.pics/abc.png')) t(false, 'Vorbedingung waifu-Rechner');
check('H5: waifu nie an 18+-Webhooks', function () use ($wf, $send, $hN, $fresh, $F, &$sent) {
    foreach ([['waifupics', ['waifu']], ['waifuim', ['waifu']]] as [$p, $tg]) {
        $fresh();
        $x = mwh_issue($wf($p, $tg), $F, true);
        if ($x === null) return false;
        if (err(fn() => $send([$x['wh']], [$hN])) === '') return false;
    }
    return true;
});
check('H5: waifu.pics nur SFW-Kategorien; ohne Beleg-Angaben kein Knopf', fn() => mwh_issue($wf('waifupics', ['blowjob']), $F, true) === null && mwh_issue($wf('waifupics', []), $F, true) === null && mwh_issue($wf('waifupics', ['waifu']), $F, false) === null);
check('Niedrig: an SFW-Ziele nur Quellen-Links auf SFW-Rechner', function () use ($wf, $send, $hS, $fresh, $F, &$sent) {
    $fresh(); $send([mwh_issue($wf('waifupics', ['waifu']), $F, true)['wh']], [$hS]); mwh_run($F);
    return count($sent) === 1 && !str_contains($sent[0]['body'], 'evil.example');
});

// ---------- M1: Protokoll
check('M1: allgemeines Protokoll ohne Konto, Namen und IP; Einzelheiten nur für die Besitzerin', function () use ($fresh, $send, $beleg, $hS, $hN, &$posts, $db, $F, $u, $oid) {
    $fresh(); $db->exec('DELETE FROM audit_log'); $posts[30] = [['wolf'], 's'];
    $send([$beleg(30)], [$hS, $hN]); mwh_run($F);
    $rows = $db->query('SELECT * FROM audit_log')->fetchAll(PDO::FETCH_ASSOC);
    $all = json_encode($rows, JSON_UNESCAPED_UNICODE);
    foreach (db_tables($db) as $tb) if (preg_match('/event|admin_audit|log_outbox/', $tb)) $all .= json_encode($db->query("SELECT * FROM $tb")->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
    $mine = $db->query("SELECT * FROM audit_log WHERE action LIKE 'GhostMedia%' OR action LIKE '%***%'")->fetchAll(PDO::FETCH_ASSOC);
    $clean = !str_contains($all, 'Allgemein') && !str_contains($all, 'Zauberwald') && !array_filter($mine, fn($r) => $r['username'] !== '' || $r['ip'] !== '' || $r['detail'] !== '' || $r['user_id'] !== null);
    $own = mwh_api($u($oid), 'wh_audit', [], true)['protokoll'];
    return $mine && $clean && str_contains(json_encode($own, JSON_UNESCAPED_UNICODE), 'Allgemein') && err(fn() => mwh_api($u($F), 'wh_audit', [], true)) === 'Unbekannte Aktion.';
});

// ---------- M2: Bereich/Adresse am Auftrag
check('M2: Adresswechsel während des Vorbereitens – nichts an die alte oder neue Adresse', function () use ($fresh, $send, $beleg, $hS, &$posts, &$onImage, $save, $url, &$sent, $F, $items) {
    $fresh(); $posts[31] = [['wolf'], 's']; $send([$beleg(31)], [$hS]);
    $onImage = fn() => $save(['id' => $hS, 'name' => 'Allgemein', 'bereich' => 'sfw', 'url' => $url('3', 'c')]);
    mwh_run($F);
    $ok = $sent === [] && $items('neu') === 0;
    $save(['id' => $hS, 'name' => 'Allgemein', 'bereich' => 'sfw', 'url' => $url('1')]);
    return $ok;
});
check('M2: Bereichswechsel beendet Wartendes, auch ein Direktwechsel fällt vor dem Senden auf; Hinweise verschwinden', function () use ($fresh, $send, $beleg, $hS, &$posts, $save, $db, &$sent, $F, $items) {
    $fresh(); $posts[32] = [['wolf'], 's']; $send([$beleg(32)], [$hS]);
    $db->prepare("UPDATE mwh_hooks SET fehler = 'Der Kanal ist nicht altersbeschränkt – nicht gesendet.' WHERE id = ?")->execute([$hS]);
    $save(['id' => $hS, 'name' => 'Allgemein', 'bereich' => 'nsfw', 'alter_ok' => 1]);
    $a = $items('neu') === 0;
    $save(['id' => $hS, 'name' => 'Allgemein', 'bereich' => 'sfw']);
    $b = !str_contains(json_encode(mwh_list($F, false), JSON_UNESCAPED_UNICODE), 'altersbeschränkt');
    $fresh(); $send([$beleg(32)], [$hS]);
    $db->prepare("UPDATE mwh_hooks SET bereich = 'nsfw' WHERE id = ?")->execute([$hS]);   // am Speichern vorbei
    mwh_run($F);
    $db->prepare("UPDATE mwh_hooks SET bereich = 'sfw' WHERE id = ?")->execute([$hS]);
    return $a && $b && $sent === [] && $items('neu') === 0;
});

// ---------- M3: Favoriten bekommen nie „frisch“
check('M3: medien.php gibt Favoriten mit $fresh = false weiter', fn() => str_contains((string)file_get_contents($root . '/medien.php'), 'mwh_annotate($r, $uid, false)') && !str_contains((string)file_get_contents($root . '/medien.php'), 'mwh_annotate($r, $uid, true) : $r'));

// ---------- M4: Alterskennzeichnung und Kanalwechsel
set_setting('botsso_url', 'https://bot.example.org'); set_setting('botsso_secret', crypto_encrypt('botsso', str_repeat('k', 48)));
$bot = [['id' => '900000000000004321', 'nsfw' => false]];
$GLOBALS['botlink_transport'] = function () use (&$bot) { return [200, json_encode(['channels' => $bot])]; };
$ok_at = function () use ($db, $hN) { $q = $db->prepare('SELECT alter_ok FROM mwh_hooks WHERE id = ?'); $q->execute([$hN]); return (int)$q->fetchColumn(); };
check('M4: „nicht altersbeschränkt“ löscht die Bestätigung', function () use ($fresh, $send, $beleg, $hN, &$posts, $F, &$sent, $ok_at, &$bot) {
    $fresh(); $posts[40] = [['wolf'], 's']; $send([$beleg(40)], [$hN]); mwh_run($F);
    $a = $sent === [] && $ok_at() === 0;
    $bot = []; $fresh(); $send([$beleg(40)], [$hN]); mwh_run($F);   // nun nicht prüfbar: trotzdem erst neu bestätigen
    return $a && $sent === [];
});
check('M4: anderer Kanal als gespeichert → neue Bestätigung, bis dahin nichts', function () use ($fresh, $send, $beleg, $hN, &$posts, $F, &$sent, $ok_at, $save, &$channel, &$bot) {
    $bot = []; $save(['id' => $hN, 'name' => 'Zauberwald', 'bereich' => 'nsfw', 'alter_ok' => 1]);
    $channel = '900000000000009999';
    $fresh(); $posts[41] = [['wolf'], 's']; $send([$beleg(41)], [$hN]); mwh_run($F);
    $a = $sent === [] && $ok_at() === 0;
    $save(['id' => $hN, 'name' => 'Zauberwald', 'bereich' => 'nsfw', 'alter_ok' => 1]);
    $fresh(); $send([$beleg(41)], [$hN]); mwh_run($F);
    $b = count($sent) === 1;
    $channel = '900000000000004321'; $save(['id' => $hN, 'name' => 'Zauberwald', 'bereich' => 'nsfw', 'url' => 'https://discord.com/api/webhooks/222222222222222222/' . str_repeat('b', 68), 'alter_ok' => 1]);
    return $a && $b;
});

// ---------- M5: unklar, nie von selbst wiederholen; nur einreihen; Doppelklick
check('M5: Zeitüberschreitung → unklar, keine Wiederholung; „Noch einmal senden“ ausdrücklich', function () use ($fresh, $send, $beleg, $hS, &$posts, $F, &$sent, &$post, $tick, $items) {
    $fresh(); $posts[50] = [['wolf'], 's']; $post = fn() => ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'Operation timed out'];
    $job = $send([$beleg(50)], [$hS])['job']; mwh_run($F); $tick(300); mwh_run($F); $tick(3600); mwh_run($F);
    $a = count($sent) === 1 && $items('unklar') === 1 && mwh_jobs($F, true)[0]['unklar'] === 1 && mwh_jobs($F, true)[0]['nochmal'] === 1;
    $post = null; mwh_retry($F, $job, true); mwh_run($F);
    return $a && count($sent) === 2 && $items('gesendet') === 1;
});
check('M5: Absturz nach dem Senden → unklar, nie erneut', function () use ($fresh, $send, $beleg, $hS, &$posts, $F, &$sent, &$post, $tick, $items) {
    $fresh(); $posts[50] = [['wolf'], 's']; $post = function () { throw new RuntimeException('Absturz'); };
    $send([$beleg(50)], [$hS]);
    try { mwh_run($F); } catch (Throwable $e) { /* wie ein abgebrochener Lauf */ }
    $post = null; $tick(300); mwh_run($F);
    return count($sent) === 1 && $items('unklar') === 1;
});
check('M5: wh_send reiht nur ein; derselbe Dialog-Wert nur einmal', function () use ($fresh, $beleg, $hS, &$posts, $u, $F, &$sent, $items) {
    $fresh(); $posts[51] = [['wolf'], 's'];
    $in = ['tokens' => json_encode([$beleg(51)]), 'hooks' => json_encode([$hS]), 'einmal' => str_repeat('a1', 16)];
    mwh_api($u($F), 'wh_send', $in, true); mwh_api($u($F), 'wh_send', $in, true);
    return $sent === [] && $items('neu') === 1 && err(fn() => mwh_api($u($F), 'wh_send', ['tokens' => $in['tokens'], 'hooks' => $in['hooks']], true)) !== '';
});

// ---------- M6: Bremsen
check('M6: dieselbe Adresse nicht doppelt – weder im selben noch im anderen Bereich', function () use ($save, $url) {
    return err(fn() => $save(['name' => 'd', 'url' => $url('1'), 'bereich' => 'sfw'])) !== '' && err(fn() => $save(['name' => 'd', 'url' => str_replace('discord.com', 'discordapp.com', $url('1')), 'bereich' => 'nsfw', 'alter_ok' => 1])) !== '';
});
check('M6: Sperre je Webhook-Nummer – Speichern oder neu Anlegen setzt sie nicht zurück', function () use ($fresh, $send, $beleg, &$posts, $hS, $save, $hook, $url, $uF, $F, &$sent, &$post) {
    $fresh(); $posts[60] = [['wolf'], 's']; $post = fn() => ['code' => 429, 'headers' => ['retry-after' => '900'], 'body' => ''];
    $send([$beleg(60)], [$hS]); mwh_run($F); $post = null;
    $save(['id' => $hS, 'name' => 'Allgemein', 'bereich' => 'sfw', 'url' => $url('1')]);
    mwh_run($F);
    $a = count($sent) === 1;
    $h = $hook('Zweit', 'sfw', $url('4', 'd')); $sent = []; $post = fn() => ['code' => 429, 'headers' => ['retry-after' => '900'], 'body' => ''];
    $send([$beleg(60)], [$h]); mwh_run($F); $post = null;
    mwh_delete($uF, $h, true);
    $h2 = $hook('Zweit neu', 'sfw', $url('4', 'd')); $send([$beleg(60)], [$h2]); mwh_run($F);
    mwh_delete($uF, $h2, true);
    return $a && count($sent) === 1;
});
check('M6: Speichern und Testen höchstens 10 in 10 Minuten', function () use ($uF, $hS, $np, $tick) {
    $np(); $tick(3600); $ok = 0;
    for ($i = 0; $i < 14; $i++) { $tick(5); if (err(fn() => mwh_save($uF, ['id' => $hS, 'name' => 'Allgemein', 'bereich' => 'sfw', 'aktiv' => 1], true)) === '') $ok++; }
    $np();
    return $ok === 10;
});
check('M6: jeder Sende-Versuch zählt zur Tagesgrenze', function () use ($fresh, $send, $beleg, &$posts, $hS, $F, &$post, $tick) {
    $fresh(); $posts[61] = [['wolf'], 's']; $post = fn() => ['code' => 429, 'headers' => ['retry-after' => '1'], 'body' => ''];
    $send([$beleg(61)], [$hS]); for ($i = 0; $i < 3; $i++) { mwh_run($F); $tick(5); }
    $post = null;
    return mwh_sent_today($F) >= 3;
});

// ---------- M7
check('M7: nach 24 Stunden endet Wartendes', function () use ($fresh, $send, $beleg, &$posts, $hS, $F, &$sent, $tick, $items) {
    $fresh(); $posts[70] = [['wolf'], 's']; $send([$beleg(70)], [$hS]); $tick(86401); mwh_run($F);
    return $sent === [] && $items('neu') === 0 && $items('abbruch') === 1;
});

// ---------- Niedrig
$chunk = fn(string $t, string $b) => $t . pack('V', strlen($b)) . $b . (strlen($b) & 1 ? "\0" : '');
$webp = fn(string $c) => 'RIFF' . pack('V', 4 + strlen($c)) . 'WEBP' . $c;
check('Niedrig: WebP behält nur bekannte Abschnitte (auch im Rahmen)', function () use ($chunk, $webp) {
    $d = $webp($chunk('VP8X', "\x0e" . str_repeat("\0", 9)) . $chunk('ANIM', str_repeat("\0", 6)) . $chunk('ANMF', str_repeat("\0", 16) . $chunk('VP8 ', 'BILD') . $chunk('JUNK', 'GEHEIM-IM-RAHMEN')) . $chunk('XYZW', 'GEHEIM-FREMD'));
    $o = (string)mwh_webp_strip($d);
    return str_contains($o, 'BILD') && !str_contains($o, 'GEHEIM') && strlen($o) === unpack('V', substr($o, 4, 4))[1] + 8;
});
check('Niedrig: „ANIM“ nur an der richtigen Stelle', function () use ($chunk, $webp) {
    return function_exists('mwh_webp_anim') && !mwh_webp_anim($webp($chunk('VP8 ', 'xxANIMxx'))) && mwh_webp_anim($webp($chunk('VP8X', "\x02" . str_repeat("\0", 9))));
});
check('Niedrig: Export mit Server-/Kanal-Kennung und wartenden SFW-Texten', function () use ($fresh, $send, $beleg, &$posts, $hS, $F) {
    $fresh(); $posts[71] = [['wolf'], 's']; $send([$beleg(71)], [$hS], ['text' => 'Wartender Gruss']);
    $x = json_encode(mwh_export($F), JSON_UNESCAPED_UNICODE);
    return str_contains($x, '800000000000000001') && str_contains($x, '900000000000004321') && str_contains($x, 'Wartender Gruss') && !str_contains($x, 'Zauberwald');
});

// ---------- N2: Altersmuster und mehrsprachige Begriffe im Freitext; Fehltreffer
check('N2: Altersangaben, weitere Begriffe und Schreibweisen werden nicht angenommen', function () {
    $bad = ['age 12', 'aged 9', '12 J.', 'sie ist 12 ans', 'age twelve', 'preschooler', 'schooler', 'elementary_student', 'little_sister', 'imouto', 'school-aged', 'niña', 'девочка', 'лоли',
        'сhild', 'menor de edad', 'школьница', '小さい女の子', 'bambina', 'barely legal', 'mi.nor', 'c h i l d', 'douze ans', 'zwölf Jahre'];
    $left = array_values(array_filter($bad, fn($w) => mwh_text_ok($w)));
    if ($left) echo '      angenommen: ' . implode(' | ', $left) . "\n";
    return !$left;
});
check('N2: exakte Namen bleiben; Kürzel im Schlagwort nur ganz', function () {
    $ok = array_filter(['kid_icarus', 'kid_buu', 'billy_the_kid', 'ursa_minor', 'jc_denton', 'no_minors'], fn($w) => nsfw_minor_term($w) || !mwh_text_ok($w));
    if ($ok) echo '      gesperrt: ' . implode(' | ', $ok) . "\n";
    return !$ok && !mwh_text_ok('react js tutorial') && !nsfw_minor_tag('react_js') && nsfw_minor_term('js') && nsfw_minor_term('jk') && !mwh_text_ok('12 J.') && mwh_text_ok('12 Uhr, Version 2.0, c h a t');
});
check('N2: Galerie nutzt dieselben Wörter je Schlagwort', function () {
    $left = array_values(array_filter(['schooler', 'elementary_student', 'school-aged', 'imouto', 'bambina', 'девочка', 'сhild', 'niña', '小さい女の子'],
        fn($w) => nsfw_allowed(['tags' => ['wolf', nsfw_norm_tag($w)], 'rating' => 's', 'title' => ''], 'all')));
    if ($left) echo '      durchgelassen: ' . implode(' ', $left) . "\n";
    return !$left;
});

// ---------- N3: eigenes Protokoll
check('N3: eine Zeile je Vorgang in eigener Tabelle, 30 Tage, Pseudonym bei Kontolöschung', function () use ($db, $r18, $oid, $u, $tick) {
    require_once __DIR__ . '/../../inc/modules/konto_loeschen.php';
    $id = auth_create('wpk' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $r18, 'Kurt');
    $name = $u($id)['username'];
    $db->exec('DELETE FROM mwh_audit');
    mwh_protocol($u($id), 'Probe', 'eins', false); mwh_protocol($u($id), 'Probe', 'zwei', true);
    if ((int)$db->query('SELECT COUNT(*) FROM mwh_audit')->fetchColumn() !== 2) return false;
    konto_loeschen($u($id));
    $rows = $db->query('SELECT user_id, wer, detail FROM mwh_audit')->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== 2) return false;
    foreach ($rows as $r) if ((int)$r['user_id'] !== 0 || $r['wer'] === $name || $r['detail'] !== '') return false;
    $tick(MWH_KEEP + 60); mwh_cleanup();
    return (int)$db->query('SELECT COUNT(*) FROM mwh_audit')->fetchColumn() === 0;
});

// ---------- N4: Fehler vor dem Absenden
check('N4: DNS-Fehler = nicht gesendet, zählt nicht, Ziel 60 s Pause, danach von selbst', function () use ($fresh, $send, $beleg, &$posts, &$sent, $hS, $F, $db, $items, $tick) {
    $fresh(); $posts[80] = [['wolf'], 's']; $send([$beleg(80)], [$hS]);
    $dns = $GLOBALS['__net_resolve'];
    $GLOBALS['__net_resolve'] = fn(string $h) => str_ends_with($h, 'discord.com') ? [] : ['93.184.216.34'];
    mwh_run($F);
    $GLOBALS['__net_resolve'] = $dns;
    $row = $db->query('SELECT status, anlauf FROM mwh_items')->fetch(PDO::FETCH_ASSOC);
    if ($row['status'] !== 'neu' || (int)$row['anlauf'] !== 0 || $sent !== []) { echo '      ' . json_encode($row) . "\n"; return false; }
    mwh_run($F); if ($sent !== []) return false;   // Pause
    $tick(); mwh_run($F);
    return count($sent) === 1 && $items('gesendet') === 1;
});
check('N4: Verbindungsfehler vor dem Absenden wird wiederholt, Serverfehler bleibt unklar', function () use ($fresh, $send, $beleg, &$posts, &$sent, &$post, $hS, $F, $items) {
    $fresh(); $posts[81] = [['wolf'], 's']; $send([$beleg(81)], [$hS]);
    $post = fn() => ['code' => 0, 'headers' => [], 'body' => '', 'error' => 'SSL', 'unsent' => true];
    mwh_run($F); if ($items('neu') !== 1) return false;
    $fresh(); $send([$beleg(81)], [$hS]); $post = fn() => ['code' => 502, 'headers' => [], 'body' => ''];
    mwh_run($F);
    return $items('unklar') === 1;
});

// ---------- N5: 18+-Ziel nur mit genanntem Kanal
check('N5: 18+-Ziel ohne Kanal wird nicht gespeichert, SFW schon', function () use (&$channel, $save, $url, $db, $F) {
    $old = $channel; $channel = '';
    $n = fn() => (int)$db->query('SELECT COUNT(*) FROM mwh_hooks')->fetchColumn(); $before = $n();
    $e = err(fn() => $save(['name' => 'OhneKanal', 'url' => $url('6', 'f'), 'bereich' => 'nsfw', 'alter_ok' => 1]));
    $ok = $e !== '' && $n() === $before;
    $channel = $old;
    return $ok;
});

// ---------- N6: Bremse ohne Löschen
check('N6: Bremsen werden in einem Schritt fortgeschrieben (nie gelöscht)', function () use ($db, $fresh) {
    $fresh();
    mwh_rate_set('z-probe', [1], 5);
    $db->exec(db_is_mysql() ? "CREATE TRIGGER mwh_nodel BEFORE DELETE ON mwh_rate FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'nicht löschen'"
        : "CREATE TRIGGER mwh_nodel BEFORE DELETE ON mwh_rate BEGIN SELECT RAISE(ABORT, 'nicht löschen'); END");
    try { mwh_rate_set('z-probe', [1, 2], 9); } finally { $db->exec('DROP TRIGGER mwh_nodel'); }
    return $db->query("SELECT takte FROM mwh_rate WHERE k = 'z-probe'")->fetchColumn() === '1,2';
});

// ---------- N1: eigene Dateien
require_once $root . '/inc/modules/medien_box.php';
$server = '';
foreach (['/usr/lib/openssh/sftp-server', '/usr/libexec/openssh/sftp-server'] as $x) if (is_executable($x)) $server = $x;
if ($server === '') echo "SKIP: kein lokaler sftp-server\n";
else {
    $GLOBALS['__ma_belegt'] = $tmp . '/belegt.json'; file_put_contents($tmp . '/belegt.json', '{"users":{}}');
    mbx_cfg_save(['host' => 'u111111-sub2.your-storagebox.de', 'user' => 'u111111-sub2', 'password' => 'attrappe', 'cap_mb' => 500]);
    $box = $tmp . '/box'; mkdir($box); $GLOBALS['__ma_sftp_cwd'] = $box;
    $c = mbx_cfg(); $c['known'] = '[u111111-sub2.your-storagebox.de]:23 ssh-ed25519 AAAA'; mbx_cfg_store($c);
    $GLOBALS['__ma_sftp_direct'] = $server . ' -R';
    mbx_test();
    for ($i = 1; $i <= 11; $i++) file_put_contents("$box/Foto$i.png", $png . str_repeat('x', $i));
    file_put_contents("$box/e926_4242.png", $png . 'e');
    mbx_index();
    $ids = []; foreach ($db->query('SELECT id FROM medien_box')->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(string)mbx_item((string)$id)['name']] = (string)$id;
    $own = $u($oid);
    $bt = fn(string $name, int $uid) => mwh_issue(mbx_post(mbx_item($ids[$name])), $uid, true)['wh'] ?? '';
    $pl = fn(string $name, int $uid) => mwh_sign(['b' => $uid, 'z' => mwh_now(), 'q' => 'eigen', 'i' => $ids[$name], 's' => 0]);
    $np(); mwh_save($own, ['name' => 'Box18', 'url' => $url('7', 'g'), 'bereich' => 'nsfw', 'alter_ok' => 1, 'aktiv' => 1], true);
    $hB = (int)$db->query("SELECT id FROM mwh_hooks WHERE name = 'Box18'")->fetchColumn();
    $go = fn(array $tk) => mwh_enqueue($u($oid), ['tokens' => json_encode($tk), 'hooks' => json_encode([$hB]), 'einmal' => ''], true);
    $view = function (array $r) { foreach ($r['bestaetigen']['dateien'] as $f) if ($row = mbx_item($f['id'])) { require_once __DIR__ . '/../../inc/modules/medien_box_bild.php'; if (!is_file(mbx_cache_file($row, 't'))) mbx_thumbs([$row]); } };
    $conf = fn(array $r, bool $ticked = true, ?string $code = null) => ($ticked && $code === null ? $view($r) : null) ?? err(fn() => mwh_confirm($u($oid), (int)$r['bestaetigen']['job'], $code ?? $r['bestaetigen']['code'], $ticked, true));
    check('N1: anderes Konto mit Ablage-Recht kann keine Box-Dateien senden', function () use ($uF, $u, $oid, $F, $pl, $send, $hN, $fresh, &$sent, $items) {
        uperm_grant($u($oid), $F, 'medien.storagebox', null, '', ['via' => 'web']);
        $fresh(); $e = err(fn() => $send([$pl('Foto1.png', $F)], [$hN])); mwh_run($F);
        return $e !== '' && $sent === [] && $items('neu') === 0;
    });
    check('N1: ohne Bestätigung geht nichts raus; Vorschau und Text kommen mit', function () use ($fresh, $go, $bt, $oid, &$sent, $items) {
        $fresh(); $r = $go([$bt('Foto1.png', $oid)]); mwh_run($oid);
        return $sent === [] && $items('warten') === 1 && count($r['bestaetigen']['dateien']) === 1 && str_contains($r['bestaetigen']['dateien'][0]['bild'], 'medien.php?box=')
            && str_contains($r['bestaetigen']['text'], 'keine heimlichen Aufnahmen') && str_contains($r['bestaetigen']['text'], 'erwachsen') && str_contains($r['bestaetigen']['text'], 'einverstanden');
    });
    check('N1: Haken und richtiger Code nötig; einmalig; protokolliert mit Kennungen', function () use ($fresh, $go, $bt, $conf, $oid, &$sent, $ids, $db) {
        $fresh(); $db->exec('DELETE FROM mwh_audit'); $r = $go([$bt('Foto1.png', $oid)]);
        if ($conf($r, false) === '' || $conf($r, true, 'falsch') === '') { echo "      ohne Haken/Code angenommen\n"; return false; }
        if (($e = $conf($r)) !== '' || $conf($r) === '') { echo "      $e\n"; return false; }
        mwh_run($oid);
        $log = (string)$db->query("SELECT detail FROM mwh_audit WHERE was = 'Dateien aus der Ablage bestätigt'")->fetchColumn();
        if (count($sent) !== 1 || !str_contains($log, $ids['Foto1.png'])) echo '      ' . count($sent) . ' ' . $log . ' ' . json_encode($db->query('SELECT status, fehler FROM mwh_items')->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE) . "\n";
        return count($sent) === 1 && str_contains($log, $ids['Foto1.png']);
    });
    check('N1: die Bestätigung gilt nur für ihren Auftrag', function () use ($fresh, $go, $bt, $conf, $oid, &$sent, $db) {
        $fresh(); $a = $go([$bt('Foto1.png', $oid)]); $b = $go([$bt('Foto2.png', $oid)]);
        if ($conf($b, true, $a['bestaetigen']['code']) === '') return false;
        if ($conf($a) !== '') return false;
        mwh_run($oid);
        return (int)$db->query('SELECT COUNT(*) FROM mwh_items WHERE job_id = ' . (int)$b['bestaetigen']['job'] . " AND status = 'warten'")->fetchColumn() === 1 && count($sent) === 1;
    });
    check('N1: höchstens 10 Dateien', function () use ($fresh, $go, $bt, $oid, $items) {
        $fresh(); $tk = []; for ($i = 1; $i <= 11; $i++) $tk[] = $bt("Foto$i.png", $oid);
        return err(fn() => $go($tk)) !== '' && $items('warten') === 0;
    });
    check('N1: <Quelle>_<Nummer> wird frisch bei der Quelle geprüft', function () use ($fresh, $go, $bt, $conf, $oid, &$sent, &$posts) {
        $fresh(); $posts[4242] = [['wolf', 'cub'], 's']; $conf($go([$bt('e926_4242.png', $oid)])); mwh_run($oid);
        if ($sent !== []) return false;
        $fresh(); unset($posts[4242]); $conf($go([$bt('e926_4242.png', $oid)])); mwh_run($oid);
        if ($sent !== []) return false;
        $fresh(); $posts[4242] = [['wolf'], 's']; $conf($go([$bt('e926_4242.png', $oid)])); mwh_run($oid);
        return count($sent) === 1;
    });
    // ---------- P2: die Bestätigung gilt für genau diese Fassung
    $aborted = fn() => (int)$db->query("SELECT COUNT(*) FROM mwh_items WHERE status IN ('neu', 'warten', 'sendet')")->fetchColumn() === 0;
    $grow = function (string $name) use ($box, $png) { file_put_contents("$box/$name", $png . 'neu' . random_bytes(40)); touch("$box/$name", time() + 100); clearstatcache(); mbx_index(); };
    check('P2: fehlt die Datei, wird nichts eingereiht', function () use ($fresh, $go, $pl, $oid, $db) {
        $fresh(); $t = $pl('Foto3.png', $oid); $db->exec("UPDATE medien_box SET hidden = 1 WHERE name = 'Foto3.png'");
        $e = err(fn() => $go([$t])); $db->exec("UPDATE medien_box SET hidden = 0 WHERE name = 'Foto3.png'");
        return $e !== '' && (int)$db->query('SELECT COUNT(*) FROM mwh_jobs')->fetchColumn() === 0;
    });
    check('P2: geändert zwischen Einreihen und Bestätigung → abgelehnt, Auftrag beendet', function () use ($fresh, $go, $bt, $conf, $view, $oid, $grow, $aborted, &$sent) {
        $fresh(); $r = $go([$bt('Foto4.png', $oid)]); $view($r); $grow('Foto4.png');
        $e = $conf($r); mwh_run($oid);
        return str_contains($e, 'geändert') && $sent === [] && $aborted();
    });
    check('P2: geändert zwischen Bestätigung und Versand → nicht gesendet', function () use ($fresh, $go, $bt, $conf, $oid, $grow, $aborted, &$sent) {
        $fresh(); $r = $go([$bt('Foto5.png', $oid)]); if ($conf($r) !== '') return false;
        $grow('Foto5.png'); mwh_run($oid);
        return $sent === [] && $aborted();
    });
    check('P2: gleiche Größe und Zeit, anderer Inhalt → Prüfsumme lehnt ab', function () use ($fresh, $go, $bt, $conf, $oid, $box, $aborted, &$sent, $db) {
        $fresh(); $r = $go([$bt('Foto6.png', $oid)]); if ($conf($r) !== '') return false;
        $f = "$box/Foto6.png"; $m = filemtime($f); $d = (string)file_get_contents($f); $d[strlen($d) - 1] = 'y'; file_put_contents($f, $d); touch($f, $m); clearstatcache(); mwh_run($oid);
        return $sent === [] && $aborted() && str_contains((string)$db->query('SELECT fehler FROM mwh_items')->fetchColumn(), 'geändert');
    });
    check('P2: ohne erzeugte Vorschau keine Bestätigung', function () use ($fresh, $go, $bt, $oid, $u, &$sent) {
        $fresh(); $r = $go([$bt('Foto7.png', $oid)]);
        return err(fn() => mwh_confirm($u($oid), (int)$r['bestaetigen']['job'], $r['bestaetigen']['code'], true, true)) !== '' && $sent === [];
    });
    // ---------- P1: Box-Namen streng
    check('P1: Kürzel im Dateinamen sperren die Datei', function () {
        $left = array_values(array_filter(['jk_girl.jpg', 'cute_jk.jpg', 'jk nude.jpg', 'nude jc sex.jpg'], fn($n) => !mbx_blocked($n)));
        if ($left) echo '      erlaubt: ' . implode(' | ', $left) . "\n";
        return !$left;
    });
    unset($GLOBALS['__ma_sftp_direct'], $GLOBALS['__ma_sftp_cwd']);
}

// ---------- P1: Freitext und Sperrliste streng, nur Galerie-Schlagwörter gelockert
check('P1: Kürzel im Freitext gesperrt, als Teil eines Schlagworts in der Galerie erlaubt', function () {
    $left = array_values(array_filter(['jk_girl', 'cute_jk', 'jk nude', 'nude jc sex', 'JK bitch', 'jc sex'], fn($t) => mwh_text_ok($t) || !nsfw_minor_term($t)));
    if ($left) echo '      erlaubt: ' . implode(' | ', $left) . "\n";
    return !$left && !nsfw_minor_tag('react_js') && nsfw_minor_tag('jk') && nsfw_minor_tag('js');
});
// ---------- P3
check('P3: nach einer Weiterleitung nie „nicht gesendet“', function () {
    $old = $GLOBALS['__net_http'];
    $GLOBALS['__net_http'] = fn(string $m, string $url) => str_ends_with($url, '/a') ? ['code' => 307, 'headers' => ['location' => 'https://example.org/b']] : ['code' => 0, 'error' => 'x', 'unsent' => true];
    $two = net_fetch('https://example.org/a', ['method' => 'POST', 'body' => 'x', 'redirects' => 3]);
    $one = net_fetch('https://example.org/b', ['method' => 'POST', 'body' => 'x']);
    $GLOBALS['__net_http'] = $old;
    return empty($two['unsent']) && !empty($one['unsent']);
});
// ---------- P4
check('P4: weitere Begriffe im Freitext', function () {
    $left = array_values(array_filter(['preschool', 'cunny', '14J', 'sie 14j', 'lil girl'], 'mwh_text_ok'));
    if ($left) echo '      angenommen: ' . implode(' | ', $left) . "\n";
    return !$left && mwh_text_ok('Hallo zusammen, 4 Bilder');
});
// ---------- P5
check('P5: Protokoll der Besitzerin blättert zu je 100', function () use ($db, $u, $oid) {
    $db->exec('DELETE FROM mwh_audit');
    for ($i = 1; $i <= 150; $i++) mwh_protocol($u($oid), 'Probe', "Nr $i", false);
    $a = mwh_api($u($oid), 'wh_audit', [], true); $b = mwh_api($u($oid), 'wh_audit', ['seite' => 2], true);
    return count($a['protokoll']) === 100 && $a['mehr'] === true && count($b['protokoll']) === 50 && $b['mehr'] === false && $b['protokoll'][49]['detail'] === 'Nr 1';
});

rmrf($tmp);
echo "\n" . ($fails ? "$fails von $n FEHLGESCHLAGEN" : "Alle $n bestanden") . " ($engine)\n";
exit($fails ? 1 : 0);
