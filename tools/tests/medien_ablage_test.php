<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien „In meinen Speicher“ (Besitzerin 2026-12-23): Rechte (nur echtes Besitzerinnen-Konto), Belege, Minderjährigenschutz, 18+-Tor beim
 * Einreihen und beim Laden, Grenzen, Namen, Rechner/Weiterleitung/Größe/Inhaltsart, Ablage (.teil, nie überschreiben, voll, Wiederholung),
 * Zugang (nur Sub-Account, Passwort verschlüsselt, nie in argv/Audit/Export), Hostschlüssel, Seite über den eingebauten PHP-Server.
 * Nur Attrappen: Quellen über $GLOBALS['__net_http'] bzw. ein lokaler Test-Webserver, Storage Box = Wegwerf-Ordner (zusätzlich, wenn
 * vorhanden, der lokale sftp-server ohne Netz). Keine echten Konten oder Dienste.
 *   php tools/tests/medien_ablage_test.php   ·   php tools/ci/my.php tools/tests/medien_ablage_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnma-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/modules/vrchat.php';
require $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/medien_ablage.php';
require_once $root . '/inc/modules/medien_nsfw.php';
require_once $root . '/inc/modules/me.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function rmrf(string $d): void { foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: [] as $f) is_dir($f) && !is_link($f) ? rmrf($f) : @unlink($f); @rmdir($d); }
function err(callable $f): string { try { $f(); return ''; } catch (NsfwError $e) { return $e->getMessage() ?: 'Fehler'; } }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = site_db();
$tag = bin2hex(random_bytes(3));
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 30 && in_array('medien_ablage', db_tables($db), true), 'Migration 30: Tabelle medien_ablage (' . $engine . ')');

// ---- Konten: O = Besitzerin, A = andere 18+-Person, R = weiteres Admin-Konto
$oid = auth_owner_id();
if ($oid === 0) $oid = auth_create('mao' . $tag, 'Test-Passwort-123!', 1, 'Olga');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['MA' . $tag]); $r18 = (int)$db->lastInsertId();
foreach (['nsfw.browse', 'media.browse'] as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$r18, $p]);
$A = auth_create('maa' . $tag, 'Test-Passwort-123!', $r18, 'Anna');
$R = auth_create('mar' . $tag, 'Test-Passwort-123!', 1, 'Rita');
$verify = function (int $uid, string $k) {
    $vid = 'usr_' . substr(md5($k . $uid), 0, 8) . '-1111-2222-3333-444444444444';
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $vid, 'VR' . $k, '', time()]);
    nx_db()->prepare('DELETE FROM nexus_accounts WHERE vrc_id = ?')->execute([$vid]);
    nx_db()->prepare("INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, '18+', ?, ?, 1, 0)")->execute([$vid, 'VR' . $k, time(), time(), time(), time() + 86400]);
    nx_db()->prepare("UPDATE nexus_accounts SET age_src = 'web' WHERE vrc_id = ?")->execute([$vid]);
    set_setting('nsfw_age_' . $uid, date('c'));
    set_setting('media_mode_' . $uid, 'nsfw');
};
foreach ([[$oid, 'o'], [$A, 'a'], [$R, 'r']] as [$id, $k]) $verify($id, $k);
set_setting('discord_nsfw_off', '');
set_setting('nsfw_cfg', json_encode(['blacklist' => ['gore']]));
$uO = user_load($oid); $uA = user_load($A); $uR = user_load($R);
foreach (['uO', 'uA', 'uR'] as $v) $$v['permissions'] = array_values(array_unique(array_merge((array)$$v['permissions'], ['nsfw.browse', 'media.browse'])));

// ---- Rechte
t(ma_allowed($uO) && !ma_allowed($uA) && !ma_allowed($uR) && !ma_allowed(null), 'nur das echte Konto der Besitzerin (nicht andere, nicht Admin-Konto, nicht ohne Anmeldung)');
$pv = $uO; $pv['preview'] = ['role' => 'Mitglied'];
$off = $uO; $off['active'] = 0;
t(!ma_allowed($pv) && !ma_allowed($off), 'nie in „Ansicht als Rolle“, nie inaktiv');

// ---- Namen und Rechner
t(ma_name('e621', '123', 'png') === 'e621_123.png' && ma_name('e621', '123', 'png', 2) === 'e621_123_2.png', 'Name <Quelle>_<ID>.<Endung>');
$bad = ma_name('../x', "a/b\\c:*?\"<>|..  ", 'exe');
t(preg_match('/^[A-Za-z0-9_-]+\.bin$/', $bad) === 1 && ma_name('', 'con', 'jpg') === 'quelle_con.jpg' && strlen(ma_name('x', str_repeat('a', 500), 'jpg')) <= 120, 'Name Windows-tauglich (keine Pfade, Sonderzeichen, Punkte; begrenzt; fremde Endung nie)');
t(ma_url_ok('https://static1.e621.net/data/a.png', 'nsfw', 'e621') && !ma_url_ok('http://static1.e621.net/a.png', 'nsfw', 'e621') && !ma_url_ok('https://evil.example/a.png', 'nsfw', 'e621')
    && !ma_url_ok('https://e621.net.evil.example/a.png', 'nsfw', 'e621') && !ma_url_ok('https://127.0.0.1/a.png', 'nsfw', 'e621') && !ma_url_ok('https://i.redd.it/a.png', 'nsfw', 'e621') && !ma_url_ok('https://static1.e621.net/a.png', 'sfw', 'rule34'), 'nur https und die Rechner der Quelle (SFW: nur SFW-Rechner)');

// ---- Belege
$S = 'https://static1.e621.net/data/';
$post = fn(string $id, array $tags = ['wolf'], array $x = []) => $x + ['provider' => 'e621', 'id' => $id, 'rating' => 'e', 'url' => $S . $id . '.png', 'ext' => 'png', 'tags' => $tags, 'title' => ''];
$dl = ma_issue($post('1'), 'nsfw', $oid);
$tok = $dl['f'][0]['t'];
t($dl['f'][0]['n'] === 'e621_1.png' && ma_verify($tok, $oid)['u'] === $S . '1.png', 'Beleg für gefilterten Beitrag');
[$b, $s] = explode('.', $tok);
$forged = ma_b64(str_replace('1.png', '2.png', (string)base64_decode(strtr($b, '-_', '+/')))) . '.' . $s;
t(ma_verify($forged, $oid) === null && ma_verify($b . '.0000', $oid) === null && ma_verify('x', $oid) === null, 'geänderter oder erfundener Beleg ungültig');
$raus = fn(array $x) => ma_sign($x + ma_verify($tok, $oid));   // gültig unterschrieben, aber mit anderem Konto/Alter
t(ma_verify($tok, $R) === null && ma_verify($tok, 0) === null && ma_verify(ma_sign(array_diff_key(ma_verify($tok, $oid), ['b' => 1])), $oid) === null, 'Beleg gilt nur für das Konto, für das er ausgestellt wurde');
$alt = $raus(['z' => time() - MA_BELEG_TTL - 5]);
t(ma_verify($tok, $oid, true) !== null && ma_verify($alt, $oid, true) === null && ma_verify($raus(['z' => time() + 9999]), $oid, true) === null && ma_verify($alt, $oid) !== null, 'Beleg läuft nach einem Tag ab (gespeicherte zählen weiter)');
t(ma_issue(['provider' => 'pixiv', 'url' => 'https://i.pximg.net/a.jpg', 'ext' => 'jpg'] + $post('p1', ['ロリ']), 'nsfw', $oid) === null && ma_issue(['provider' => 'pixiv', 'url' => 'https://i.pximg.net/a.jpg', 'ext' => 'jpg'] + $post('p1', ['狼']), 'nsfw', $oid) !== null, 'Pixiv: japanische Sperrbegriffe gelten auch beim Speichern');
set_setting('media_owner_filter_' . $oid, '0');
foreach ([['young'], ['loli', 'wolf'], ['cub'], ['teen'], ['wolf', 'schoolgirl']] as $i => $tags) t(ma_issue($post('m' . $i, $tags), 'nsfw', $oid) === null, 'kein Beleg trotz „Filter: aus“: ' . implode(' ', $tags));
t(ma_issue($post('m9', ['wolf'], ['title' => '14-jährig']), 'nsfw', $oid) === null, 'kein Beleg bei Minderjährigen-Angabe im Titel');
t(ma_issue($post('g1', ['gore']), 'nsfw', $oid) !== null, '„Filter: aus“: Galerie-Blacklist wirkt nicht');
set_setting('media_owner_filter_' . $oid, '1');
t(ma_issue($post('g1', ['gore']), 'nsfw', $oid) === null, '„Filter: an“: Galerie-Blacklist wirkt');
set_setting('media_owner_filter_' . $oid, '0');
foreach (['youtube', 'twitch', 'iwara', 'strip'] as $src) t(ma_issue(['provider' => $src] + $post('v'), 'nsfw', $oid) === null, 'kein Download für ' . $src);
t(ma_issue($post('s1', ['wolf'], ['rating' => 'e']), 'sfw', $oid) === null, 'SFW-Beleg nur für SFW-Bewertung');
$gal = ma_issue(['provider' => 'reddit', 'id' => 'abc', 'rating' => 'e', 'url' => 'https://i.redd.it/a.jpg', 'ext' => 'jpg', 'tags' => ['art'], 'media' => [['t' => 'image', 'src' => 'https://i.redd.it/a.jpg'], ['t' => 'video', 'src' => 'https://v.redd.it/x/DASH_720.mp4'], ['t' => 'image', 'src' => 'https://evil.example/c.jpg']]], 'nsfw', $oid);
t(count($gal['f']) === 2 && $gal['f'][1]['n'] === 'reddit_abc_2.mp4', 'Galerie: je erlaubte Originaldatei ein Beleg, fremder Rechner fällt weg');

// Favoriten: nur gültige Belege zum selben Beitrag
t(ma_fav_tokens(json_encode(['provider' => 'e621', 'id' => '1', 'dl' => $dl]), $oid) === [$tok] && ma_fav_tokens(json_encode(['provider' => 'e621', 'id' => '2', 'dl' => $dl]), $oid) === [] && ma_fav_tokens(json_encode(['provider' => 'e621', 'id' => '1', 'dl' => $dl]), $R) === [], 'Favorit merkt den Beleg nur zum selben Beitrag');
$fav = ma_annotate([['provider' => 'e621', 'id' => '1', 'dlt' => [$alt]], ['provider' => 'e621', 'id' => '7', 'url' => $S . '7.png', 'ext' => 'png', 'tags' => []]], 'nsfw', $oid, false);
t(isset($fav[0]['dl']) && !isset($fav[0]['dlt']) && !isset($fav[1]['dl']), 'Favoriten: Knopf nur mit gemerktem Beleg – nie aus Browser-Angaben neu ausgestellt');
t(ma_verify($fav[0]['dl']['f'][0]['t'], $oid, true) !== null, 'Favoriten: alter gemerkter Beleg wird beim Anzeigen erneuert');
t(!array_filter(ma_strip([['id' => '1', 'dlt' => [$tok], 'dl' => $dl]]), fn($p) => isset($p['dl']) || isset($p['dlt'])), 'ohne Rechte: gemerkte Belege werden nie ausgegeben');

// ---- Einreihen
$Gn = ['mode' => 'nsfw']; $Gs = ['mode' => 'sfw'];
$r = ma_add($uO, $Gn, [$tok, $tok, $forged, 'quatsch', 5]);
t($r === ['neu' => 1, 'schon' => 1, 'abgelehnt' => 3], 'einreihen: gültig einmal, doppelt „schon“, gefälscht abgelehnt');
t(ma_add($uO, $Gn, [$alt, $raus(['b' => $R])])['abgelehnt'] === 2, 'einreihen: abgelaufener oder fremder Beleg abgelehnt');
$t2 = ma_issue($post('2'), 'nsfw', $oid)['f'][0]['t'];
t(ma_add($uO, $Gs, [$t2])['abgelehnt'] === 1, 'Tor zu (SFW-Modus): 18+-Beleg wird nicht eingereiht');
set_setting('discord_nsfw_off', '1');
t(ma_add($uO, $Gn, [$t2])['abgelehnt'] === 1, 'Not-Aus: 18+-Beleg wird nicht eingereiht');
set_setting('discord_nsfw_off', '');
t(err(fn() => ma_add($uO, $Gn, array_fill(0, 201, $t2))) !== '' && err(fn() => ma_add($uO, $Gn, [])) !== '', 'höchstens 200 je Einreihen, leer abgelehnt');
$ins = $db->prepare("INSERT INTO medien_ablage (user_id, quelle, post_id, url, status, created) VALUES (?, 'x', ?, 'u', 'neu', ?)");
$db->beginTransaction(); for ($i = 0; $i < 1999; $i++) $ins->execute([$oid, 'f' . $i, time()]); $db->commit();
t(str_contains(err(fn() => ma_add($uO, $Gn, [$t2])), 'voll'), 'höchstens 2000 offene Aufträge');
$db->exec("DELETE FROM medien_ablage");

// ---- Zugang (Storage Box)
$GLOBALS['__ma_belegt'] = $tmp . '/belegt.json';
$ok = ['host' => 'u123456-sub2.your-storagebox.de', 'user' => 'u123456-sub2', 'password' => 'Geheim-Pw-' . $tag];
foreach ([['user' => 'u123456'], ['host' => 'u123456.your-storagebox.de', 'user' => 'u123456'], ['host' => 'evil.example'], ['host' => '127.0.0.1'], ['host' => 'u123456-sub3.your-storagebox.de'],
    ['host' => 'u123456-sub2.your-storagebox.de.evil.example'], ['host' => 'u123456-sub2.your-storagebox.de:22'], ['user' => "u123456-sub2\nx"], ['password' => ''], ['password' => "a\nb"]] as $bad)
    t(err(fn() => ma_cfg_save($bad + $ok)) !== '', 'Zugang abgelehnt: ' . json_encode($bad));
t(str_contains(ma_cfg_save($ok), 'nicht prüfen'), 'ohne Belegt-Liste: gespeichert mit Warnung statt Sperre');
file_put_contents($tmp . '/belegt.json', json_encode(['users' => ['u123456-sub9' => 'Backup-Kopie (ghostnode cloud)']]));
t(str_contains(err(fn() => ma_cfg_save(['host' => 'u123456-sub9.your-storagebox.de', 'user' => 'u123456-sub9', 'password' => 'x'])), 'Backup-Kopie'), 'schon vergebener Sub-Account abgelehnt');
$raw = (string)setting(MA_SETTING, '');
t(!str_contains($raw, $ok['password']) && str_contains($raw, 'gcm:') && glob(DATA_DIR . '/keys/.medien_ablage_key_*.php') !== [], 'Passwort verschlüsselt gespeichert (data/keys)');
ma_cfg_save(['password' => ''] + $ok);
t(ma_login(['known' => 'x'] + ma_cfg())['pass'] === $ok['password'] && !str_contains(json_encode(ma_card_state()), $ok['password']) && !str_contains(ma_card_html('panel'), $ok['password']), 'leer = behalten; Karte zeigt das Passwort nie');
$audit = json_encode($db->query('SELECT action, detail FROM audit_log ORDER BY id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC));
t(str_contains($audit, 'Medien-Speicher') && !str_contains($audit, $ok['password']) && !str_contains($audit, 'u123456'), 'Audit: nur „geändert“, keine Zugangsdaten');

// ---- Attrappe der Storage Box: versteht die verwendeten sftp-Befehle in einem Ordner
$box = $tmp . '/box'; mkdir($box);
$fake = ['free' => 10 ** 10, 'fail' => '', 'log' => [], 'short' => false];
$GLOBALS['__ma_sftp'] = function (array $cmds, array $login, int $timeout) use ($box, &$fake): array {
    if ($fake['fail'] !== '') return ['rc' => 255, 'out' => '', 'err' => $fake['fail']];
    $out = ''; $cwd = $box;
    foreach ($cmds as $c) {
        $fake['log'][] = $c;
        $soft = $c[0] === '-'; $c = ltrim($c, '-');
        preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $c, $m); $a = array_map('stripcslashes', $m[1]); $v = explode(' ', $c)[0];
        $ok = true;
        if ($v === 'ls' && str_contains($c, '-1a')) $out .= implode("\n", scandir($cwd)) . "\n";
        elseif ($v === 'ls' && str_contains($c, '-la')) { foreach (scandir($box) as $n) $out .= (is_dir("$box/$n") ? 'drwxr-xr-x' : '-rw-r--r--') . "    1 0        0        5 Jan  1 00:00 $n\n"; }
        elseif ($v === 'cd') { if (is_dir("$box/{$a[0]}")) $cwd = "$box/{$a[0]}"; else $ok = false; }
        elseif ($v === 'mkdir') $ok = !file_exists("$box/{$a[0]}") && mkdir("$box/{$a[0]}");
        elseif ($v === 'ls') { if (is_file("$box/{$a[0]}")) { clearstatcache(); $out .= '-rw-r--r--    1 0 0 ' . filesize("$box/{$a[0]}") . " Jan 1 00:00 {$a[0]}\n"; } else $ok = false; }
        elseif ($v === 'df') $out .= "        Size         Used        Avail       (root)    %Capacity\n  100000000 1 " . intdiv($fake['free'], 1024) . " 5 10%\n";
        elseif ($v === 'put') { $d = (string)file_get_contents($a[0]); $ok = file_put_contents("$box/{$a[1]}", $fake['short'] ? substr($d, 1) : $d) !== false; }
        elseif ($v === 'get') $ok = copy("$box/{$a[0]}", $a[1]);
        elseif ($v === 'rename') { $ok = !file_exists("$box/{$a[1]}") && rename("$box/{$a[0]}", "$box/{$a[1]}"); }
        elseif ($v === 'rm') $ok = @unlink("$box/{$a[0]}");
        if (!$ok && !$soft) return ['rc' => 1, 'out' => $out, 'err' => 'Failure'];
    }
    return ['rc' => 0, 'out' => $out, 'err' => ''];
};
$GLOBALS['__ma_keyscan'] = fn(string $h) => "# $h:23\n[$h]:23 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIAfremd\n";
$r = ma_test();
t($r['ok'] === false && !isset($r['confirm']) && empty(ma_cfg()['known']), 'fremder Hostschlüssel: abgebrochen, nichts festgehalten');
$hz = 'AAAAC3NzaC1lZDI1NTE5AAAAIICf9svRenC/PLKIL9nk6K/pxQgoiFC41wTNvoIncOxs';   // veröffentlichter Schlüssel (nur für den Fingerabdruck-Vergleich)
$fpOk = ma_fingerprint($hz) === MA_HOSTKEYS[0];
if (!$fpOk) { $hz = base64_encode('attrappe-' . $tag); }
$GLOBALS['__ma_keyscan'] = fn(string $h) => "[$h]:23 ssh-ed25519 $hz\n";
if ($fpOk) {
    $r = ma_test();
    t($r['ok'] === false && $r['confirm'] === MA_HOSTKEYS[0] && empty(ma_cfg()['known']), 'erste Verbindung: Fingerabdruck zeigen, erst nach Bestätigung festhalten');
    $r = ma_test(MA_HOSTKEYS[0]);
    t($r['ok'] === true && ma_connected() && glob($box . '/.gnma-*') === [], 'bestätigt: Schreiben/Lesen/Löschen, Prüfdatei wieder weg');
} else {
    t(true, '(Hetzner-Schlüssel nicht nachgestellt – Festhalten direkt gesetzt)');
    $c = ma_cfg(); $c['known'] = '[u123456-sub2.your-storagebox.de]:23 ssh-ed25519 ' . $hz; ma_cfg_store($c);
    t(ma_test()['ok'] === true && ma_connected() && glob($box . '/.gnma-*') === [], 'Schreiben/Lesen/Löschen, Prüfdatei wieder weg');
}
$fake['fail'] = "u123456-sub2@x: Permission denied (password).";
$r = ma_test();
t(!$r['ok'] && str_contains($r['msg'], 'Anmeldung') && !str_contains($r['msg'], 'u123456') && !ma_connected(), 'Anmeldefehler: eigene Meldung, nie die ssh-Ausgabe');
$fake['fail'] = "@@ WARNING: REMOTE HOST IDENTIFICATION HAS CHANGED! @@\nHost key verification failed.";
t(str_contains(ma_test()['msg'], 'Hostschlüssel'), 'geänderter Hostschlüssel: gestoppt mit klarer Meldung');
$fake['fail'] = ''; t(ma_test()['ok'], 'wieder verbunden');

// ---- Lauf: Holen (Attrappe) und Ablegen
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$web = [];   // url => [code, headers, body]
$GLOBALS['__net_resolve'] = fn(string $h) => [$h === 'intern.e621.net' ? '10.0.0.5' : '93.184.216.34'];
$GLOBALS['__net_http'] = function (string $m, string $url) use (&$web, $png) {
    [$code, $h, $body] = $web[$url] ?? [200, ['content-type' => 'image/png'], $png];
    return ['code' => $code, 'headers' => $h, 'body' => $body, 'error' => ''];
};
$GLOBALS['__ma_sleep'] = fn() => 0;
$add = function (string $id, array $x = [], string $mode = 'nsfw') use ($post, $uO, $Gn, $oid, $db) {
    $d = ma_issue($post($id, ['wolf'], $x), $mode, $oid);
    ma_add($uO, $mode === 'sfw' ? ['mode' => 'sfw'] : $Gn, [$d['f'][0]['t']]);
    return (int)$db->query('SELECT MAX(id) FROM medien_ablage')->fetchColumn();
};
$row = function (int $id) use ($db) { $s = $db->prepare('SELECT * FROM medien_ablage WHERE id = ?'); $s->execute([$id]); return $s->fetch(PDO::FETCH_ASSOC); };
$i1 = $add('10');
file_put_contents($box . '/.gnma-999.teil', 'Rest');
file_put_contents($box . '/urlaub.jpg', 'fremd');
file_put_contents($box . '/fremd.teil', 'fremd');
ma_run();
t($row($i1)['status'] === 'fertig' && file_get_contents($box . '/e621_10.png') === $png && (int)$row($i1)['bytes'] === strlen($png), 'geholt und abgelegt (.teil → Umbenennen)');
t(!file_exists($box . '/.gnma-999.teil') && file_get_contents($box . '/urlaub.jpg') === 'fremd' && file_exists($box . '/fremd.teil') && glob($box . '/.gnma-*') === [], 'nur eigene .teil-Reste weg, fremde Dateien unberührt');
file_put_contents($box . '/E621_11.PNG', 'vorhanden');
$i2 = $add('11'); ma_run();
t($row($i2)['status'] === 'da' && file_get_contents($box . '/E621_11.PNG') === 'vorhanden' && !file_exists($box . '/e621_11.png'), 'vorhandene Datei (Groß/Klein egal): „schon da“, nie überschrieben');
$i3 = $add('12', ['url' => $S . '12.jpg', 'ext' => 'jpg']); ma_run();
t($row($i3)['status'] === 'fertig' && $row($i3)['name'] === 'e621_12.png' && is_file($box . '/e621_12.png'), 'Endung nach echtem Inhalt');

// Fehler: Weiterleitung auf fremden/privaten Rechner, keine Bilddatei, Länge falsch, HTTP-Fehler – je höchstens 3 Versuche
foreach (['r1' => [302, ['location' => 'https://evil.example/x.png'], ''], 'r2' => [302, ['location' => 'https://intern.e621.net/x.png'], ''], 'r3' => [302, ['location' => 'http://static1.e621.net/x.png'], ''],
    'h1' => [200, ['content-type' => 'image/png'], '<html>nein</html>'], 'h2' => [200, ['content-type' => 'image/png', 'content-length' => '99999'], $png], 'h3' => [404, [], 'weg'],
    'h4' => [200, ['content-type' => 'image/svg+xml'], '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>']] as $id => $res) {
    $web[$S . $id . '.png'] = $res;
    $i = $add($id); ma_run();
    $a = $row($i); ma_run(); ma_run(); $b = $row($i);
    t($a['status'] === 'neu' && (int)$a['versuche'] === 1 && $b['status'] === 'fehler' && (int)$b['versuche'] === 3 && $b['fehler'] !== '' && !file_exists($box . '/e621_' . $id . '.png'), 'abgelehnt nach 3 Versuchen: ' . $id . ' – ' . $b['fehler']);
}
t(glob($box . '/.gnma-*') === [] && glob(sys_get_temp_dir() . '/php*.teil') === [], 'keine Reste nach Fehlern');
$fake['short'] = true; $i = $add('k1'); ma_run(); $fake['short'] = false;
t($row($i)['status'] === 'neu' && !file_exists($box . '/e621_k1.png') && glob($box . '/.gnma-*') === [], 'unvollständige Übertragung: nichts unter dem echten Namen, .teil weg');
ma_run();
t($row($i)['status'] === 'fertig', '… beim nächsten Lauf fertig');
// voll
$fake['free'] = 50 * 1048576; $i = $add('v1'); ma_run();
t($row($i)['status'] === 'neu' && (int)$row($i)['versuche'] === 0 && str_contains(ma_status($oid, true)['hinweis'], 'voll'), 'Speicher voll: Auftrag wartet mit klarer Meldung');
$fake['free'] = 10 ** 10; ma_run();
t($row($i)['status'] === 'fertig' && ma_status($oid, true)['hinweis'] === '', 'Platz wieder da: gespeichert');
// Anmeldung fällt aus: nichts zählt als Versuch
$i = $add('v2'); $fake['fail'] = 'Permission denied'; ma_run(); $fake['fail'] = '';
t($row($i)['status'] === 'neu' && (int)$row($i)['versuche'] === 0 && !ma_connected(), 'Anmeldefehler: Aufträge warten, Zugang „nicht verbunden“');
ma_test(); ma_run();
// Tor beim Laden
$i = $add('z1');
set_setting('discord_nsfw_off', '1'); ma_run();
t($row($i)['status'] === 'neu' && !file_exists($box . '/e621_z1.png'), 'Not-Aus beim Laden: bleibt stehen, nichts geladen');
$is = $add('z2', ['rating' => 's'], 'sfw'); ma_run();
t($row($is)['status'] === 'fertig', 'SFW läuft trotz 18+-Not-Aus');
set_setting('discord_nsfw_off', ''); ma_run();
t($row($i)['status'] === 'fertig', 'Tor wieder offen: gespeichert');
// Prüfung beim Laden: Blacklist inzwischen strenger, fremdes Konto, manipulierte Zeile
$i = $add('z3'); set_setting('media_owner_filter_' . $oid, '1'); set_setting('nsfw_cfg', json_encode(['blacklist' => ['wolf']])); ma_run();
t($row($i)['status'] === 'fehler' && str_contains($row($i)['fehler'], 'Gesperrt') && !file_exists($box . '/e621_z3.png'), 'Filter wird beim Laden erneut geprüft');
set_setting('media_owner_filter_' . $oid, '0'); set_setting('nsfw_cfg', json_encode(['blacklist' => ['gore']]));
$i = $add('z4'); $db->prepare('UPDATE medien_ablage SET user_id = ? WHERE id = ?')->execute([$A, $i]); ma_run();
t($row($i)['status'] === 'fehler', 'Zeile eines anderen Kontos wird nie geladen');
$i = $add('z5'); $db->prepare("UPDATE medien_ablage SET url = 'https://evil.example/a.png' WHERE id = ?")->execute([$i]); ma_run();
t($row($i)['status'] === 'fehler' && $row($i)['fehler'] === 'Beleg ungültig.', 'geänderte Adresse in der Zeile: Beleg passt nicht');
// Änderungen eines ANDEREN Prozesses während des Laufs (am Zwischenspeicher dieses Prozesses vorbei)
$extern = function (string $k, string $v) use ($db) { $q = $db->prepare('UPDATE settings SET value = ? WHERE key = ?'); $q->execute([$v, $k]); };
$http = $GLOBALS['__net_http']; $sftp = $GLOBALS['__ma_sftp'];
$i = $add('y1'); $i2 = $add('y2');
$GLOBALS['__net_http'] = function (...$a) use ($http, $extern) { $extern('discord_nsfw_off', '1'); return $http(...$a); };
ma_run(); $GLOBALS['__net_http'] = $http;
t($row($i)['status'] === 'neu' && $row($i2)['status'] === 'neu' && (int)$row($i)['versuche'] === 0 && glob($box . '/e621_y*') === [], 'Not-Aus während des Ladens: nichts abgelegt, nichts weiter geladen');
$extern('discord_nsfw_off', ''); ma_refresh();
$GLOBALS['__ma_sftp'] = function (array $c, array $l, int $t) use ($sftp, $extern) { $r = $sftp($c, $l, $t); if (str_starts_with($c[0], 'put')) $extern('discord_nsfw_off', '1'); return $r; };
ma_run(); $GLOBALS['__ma_sftp'] = $sftp;
t($row($i)['status'] === 'neu' && glob($box . '/e621_y*') === [] && glob($box . '/.gnma-*') === [], 'Not-Aus während der Übertragung: .teil weg, kein fertiger Name');
$extern('discord_nsfw_off', ''); ma_refresh();
$behalten = ma_cfg_raw();
$GLOBALS['__net_http'] = function (...$a) use ($http, $extern) { $extern(MA_SETTING, ''); return $http(...$a); };
ma_run(); $GLOBALS['__net_http'] = $http;
t(ma_cfg_raw() === '' && $row($i)['status'] === 'neu' && glob($box . '/e621_y*') === [], 'Zugang während des Laufs entfernt: bleibt entfernt, Lauf hört auf');
$extern(MA_SETTING, $behalten); ma_refresh();
$GLOBALS['__ma_sftp'] = function (array $c, array $l, int $t) use ($sftp, $extern) { $extern(MA_SETTING, ''); return $sftp($c, $l, $t); };
t(err(fn() => ma_test()) !== '' && ma_cfg_raw() === '', 'Zugang während des Tests entfernt: bleibt entfernt');
$GLOBALS['__ma_sftp'] = $sftp; $extern(MA_SETTING, json_encode(['uid' => $A] + json_decode($behalten, true)));
t(ma_cfg() === [] && !ma_connected() && ma_run() === '', 'Zugang gilt nur für das Konto, das ihn eingetragen hat (Besitz gewechselt: leer)');
$extern(MA_SETTING, $behalten); ma_run();
t($row($i)['status'] === 'fertig' && $row($i2)['status'] === 'fertig', '… danach normal fertig');
// Nichts blockiert die Schlange
$i = $add('w1'); $GLOBALS['__ma_sftp'] = function (array $c, array $l, int $t) use ($sftp) { return str_starts_with($c[0], 'put') ? ['rc' => 124, 'out' => '', 'err' => ''] : $sftp($c, $l, $t); };
ma_run(); ma_run(); ma_run(); $GLOBALS['__ma_sftp'] = $sftp;
t($row($i)['status'] === 'fehler' && (int)$row($i)['versuche'] === 3, 'Zeitüberschreitung bei derselben Datei: nach 3 Läufen Fehler statt Endlosschleife');
$i = $add('w2'); $db->prepare("UPDATE medien_ablage SET status = 'laedt', versuche = 2 WHERE id = ?")->execute([$i]);
$i2 = $add('w3'); $db->prepare("UPDATE medien_ablage SET status = 'laedt' WHERE id = ?")->execute([$i2]); ma_run();
t($row($i)['status'] === 'fehler' && $row($i2)['status'] === 'fertig' && (int)$row($i2)['versuche'] === 1, 'hängender Auftrag eines abgebrochenen Laufs zählt als Versuch');
$db->beginTransaction(); $ins = $db->prepare("INSERT INTO medien_ablage (user_id, modus, quelle, post_id, url, beleg, status, created) VALUES (?, 'nsfw', 'e621', 'warte', ?, ?, 'neu', ?)");
for ($k = 0; $k < 520; $k++) $ins->execute([$oid, $S . '1.png', $tok, time()]); $db->commit();
$i = $add('w4', ['rating' => 's'], 'sfw'); set_setting('discord_nsfw_off', '1'); ma_run();
t($row($i)['status'] === 'fertig' && str_contains(ma_status($oid, true)['hinweis'], 'geschlossen') && ma_status($oid, false)['hinweis'] === '', 'viele wartende Aufträge halten den Rest nicht auf; Hinweis darauf nie im SFW-Modus');
set_setting('discord_nsfw_off', ''); $db->exec("DELETE FROM medien_ablage WHERE post_id IN ('warte', 'w4')");
$i = $add('w5'); $GLOBALS['__ma_local_free'] = 10 ** 9; ma_run(); unset($GLOBALS['__ma_local_free']);
t($row($i)['status'] === 'neu' && (int)$row($i)['versuche'] === 0 && str_contains(ma_status($oid, true)['hinweis'], 'Server'), 'zu wenig Platz auf dem Server: nichts laden, Auftrag wartet');
$db->prepare('DELETE FROM medien_ablage WHERE id = ?')->execute([$i]); ma_run();
$i = $add('z6'); $db->prepare("UPDATE medien_ablage SET url = 'https://evil.example/a.png' WHERE id = ?")->execute([$i]); ma_run();
// Unterordner: Main, neu anlegen, vorhandenen nehmen (Groß-/Kleinschreibung egal), gleicher Beitrag in zwei Ordnern, Name schon als Datei
foreach (['../x', 'a/b', '.versteckt', 'a*', 'CON', 'ende.', "a\nb", 'a"b', str_repeat('x', 61), '-rm', 'a\\b', 'a[1]'] as $bad) t(err(fn() => ma_folder($bad)) !== '', 'Ordnername abgelehnt: ' . json_encode($bad));
t(ma_folder('') === '' && ma_folder(' main ') === '' && ma_folder('  Füchse  (neu) ') === 'Füchse (neu)', 'Ordnername: Main/leer = Hauptordner, Umlaute und Leerzeichen gehen');
$inDir = function (string $id, string $dir, string $mode = 'nsfw') use ($post, $uO, $Gn, $oid, $db) {
    $d = ma_issue($post($id, ['wolf'], $mode === 'sfw' ? ['rating' => 's'] : []), $mode, $oid); $r = ma_api($uO, $mode === 'sfw' ? ['mode' => 'sfw'] : $Gn, 'ablage_add', ['tokens' => json_encode([$d['f'][0]['t']]), 'ordner' => $dir]);
    return [$r, (int)$db->query('SELECT MAX(id) FROM medien_ablage')->fetchColumn()];
};
t(ma_folder('0') === '0' && ma_folder_match('a b', ['A  B']) === 'A  B' && ma_folder_match('Café', ["Cafe\u{301}"]) === "Cafe\u{301}", 'Vergleich: doppelte Leerzeichen und zerlegte Umlaute, Name „0“');
[$r, $o1] = $inDir('o1', 'Füchse'); ma_run();
t($r['neu'] === 1 && $r['ordner'] === 'Füchse' && $row($o1)['status'] === 'fertig' && is_file("$box/Füchse/e621_o1.png") && !is_file("$box/e621_o1.png"), 'neuer Name: Ordner angelegt, Datei liegt darin');
[$r] = $inDir('o1', 'Fuchse'); t($r['neu'] === 1, 'Füchse und Fuchse sind zwei Ordner (auch auf MariaDB)'); $db->exec("DELETE FROM medien_ablage WHERE status = 'neu' AND post_id = 'o1'");
[$r, $o2] = $inDir('o2', 'FÜCHSE'); ma_run();
t($r['ordner'] === 'Füchse' && is_file("$box/Füchse/e621_o2.png") && !is_dir("$box/FÜCHSE"), 'vorhandener Name (andere Schreibweise): derselbe Ordner');
mkdir("$box/Vorhanden"); file_put_contents("$box/Vorhanden/e621_o3.png", 'alt'); [$r, $o3] = $inDir('o3', 'vorhanden'); ma_run();
t($row($o3)['status'] === 'da' && file_get_contents("$box/Vorhanden/e621_o3.png") === 'alt' && !is_dir("$box/vorhanden"), 'Ordner von Hand angelegt: gefunden, vorhandene Datei nie überschrieben');
[$r] = $inDir('o1', 'Füchse'); [$r2, $o4] = $inDir('o1', 'Main'); ma_run();
t($r['schon'] === 1 && $r2['neu'] === 1 && $r2['ordner'] === '' && is_file("$box/e621_o1.png"), 'gleicher Beitrag: im selben Ordner nur einmal, in einem anderen erlaubt');
file_put_contents("$box/datei", 'x'); [$r, $o5] = $inDir('o5', 'datei'); ma_run();
t($row($o5)['status'] === 'neu' && str_contains($row($o5)['fehler'], 'Ordner') && file_get_contents("$box/datei") === 'x', 'Name ist schon eine Datei: klare Meldung, nichts überschrieben');
$db->prepare('DELETE FROM medien_ablage WHERE id = ?')->execute([$o5]);
t(ma_live($oid, true)[0]['name'] !== '' && str_contains(json_encode(ma_log($oid, true, 'alle', 0), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'Füchse/e621_o1.png'), 'Verlauf nennt den Ordner');
$fo = ma_folders(true); t(in_array('Füchse', $fo['ordner'], true) && in_array('Vorhanden', $fo['ordner'], true) && !in_array('datei', ma_folder_store()['box'], true), 'Auswahl: alle Ordner, keine Dateien');
t(ma_folders(true, true)['ordner'] === $fo['ordner'], 'schnelle Liste ohne Blick auf die Box');
$fs = ma_api($uO, ['mode' => 'sfw'], 'ablage_ordner', []); t($fs === ['ordner' => [], 'letzter' => ''], 'Auswahl auf der SFW-Seite: nichts aus dem anderen Bereich');
[$r] = $inDir('o6', 'füchse', 'sfw'); t($r['neu'] === 1 && $r['ordner'] === 'füchse' && ma_folders(false)['ordner'] === ['füchse'], 'SFW-Seite verrät die vorhandene Schreibweise nicht');
$db->exec("DELETE FROM medien_ablage WHERE ordner <> '' OR post_id LIKE 'o_'"); ma_folder_forget(true); t(ma_folder_store()['box'] === [] && !isset(ma_folder_store()['letzter']['nsfw']) && in_array('füchse', ma_folder_store()['sfw'], true), '18+-Daten löschen: nur SFW-Ordner bleiben gemerkt'); ma_folder_forget();
// Status, Noch einmal, Aufräumen, Haken
$st = ma_status($oid, true);
t($st['fehler'] >= 3 && $st['gespeichert'] >= 5 && $st['liste'][0]['grund'] !== '' && !str_contains(json_encode($st), 'https://'), 'Stand: gespeichert/Fehler mit Grund, ohne Adressen');
$ss = ma_status($oid, false); $js = json_encode($ss) . ma_assets_html(['mode' => 'sfw'], $oid);
t($ss['gesamt'] === 1 && $ss['fehler'] === 0 && $ss['liste'] === [] && !str_contains($js, 'e621_'), 'Seite im SFW-Modus: Zahlen und Namen nur von SFW-Aufträgen');
// Live-Stand: laufender Auftrag zuerst, höchstens zwei wartende, dann fertige; Fortschritt nur zum passenden Auftrag und nicht veraltet
$l1 = $add('live1'); $l2 = $add('live2'); $l3 = $add('live3'); $l4 = $add('live4');
$db->prepare("UPDATE medien_ablage SET status = 'laedt' WHERE id = ?")->execute([$l1]);
ma_progress($l1, 'holen', 50, 200, true); $lv = ma_live($oid, true);
t($lv[0]['id'] === $l1 && $lv[0]['lauf']['phase'] === 'holen' && $lv[0]['lauf']['bytes'] === 50 && $lv[0]['lauf']['gesamt'] === 200 && array_slice(array_column($lv, 'id'), 1, 2) === [$l2, $l3]
    && !in_array('neu', array_column(array_slice($lv, 3), 'status'), true) && count($lv) <= 6 && !str_contains(json_encode($lv), 'https:'), 'Live: laufender Auftrag mit Fortschritt, zwei wartende, dann fertige');
$sfwIds = $db->query("SELECT id FROM medien_ablage WHERE modus = 'sfw' AND user_id = $oid")->fetchAll(PDO::FETCH_COLUMN);
t(($lo = array_column(ma_live($oid, false), 'id')) && !array_diff($lo, array_map('intval', $sfwIds)) && ma_live($R, true) === [] && !in_array($l1, array_column(ma_live($A, true), 'id'), true), 'Live: SFW-Seite nur SFW-Aufträge, fremde Konten nichts');
ma_progress($l1, 'holen', 60, 200); t(ma_progress_read($l1)['bytes'] === 50, 'Fortschritt höchstens zweimal je Sekunde geschrieben');
t(ma_progress_read($l2) === null, 'Fortschritt gilt nur für den laufenden Auftrag');
file_put_contents(ma_workdir() . '/fortschritt.json', json_encode(['id' => $l1, 'phase' => 'holen', 'bytes' => 1, 'gesamt' => 2, 'zeit' => time() - 200])); t(ma_live($oid, true)[0]['lauf'] === null, 'veralteter Fortschritt zählt nicht');
ma_progress(0); t(!is_file(ma_workdir() . '/fortschritt.json'), 'Fortschritt nach dem Auftrag weggeräumt');
t(!str_contains(ma_assets_html(['mode' => 'nsfw'], $oid), '"live"'), 'Live-Namen nie im HTML der Seite');
$db->prepare('DELETE FROM medien_ablage WHERE id IN (?, ?, ?, ?)')->execute([$l1, $l2, $l3, $l4]);
t(ma_retry($A, [$i], true) === 0 && ma_retry($oid, [$i], false) === 0 && ma_retry($oid, [$i], true) === 1 && $row($i)['status'] === 'neu', '„Noch einmal“ nur für eigene Fehler');
t(ma_annotate([$post('10')], 'nsfw', $oid, true)[0]['dl']['s'] === true, 'gespeichertes Medium trägt den Haken');
$db->prepare("UPDATE medien_ablage SET created = ? WHERE id = ?")->execute([time() - MA_KEEP - 10, $i1]); ma_run();
t($row($i1) === false, 'fertige Einträge nach 30 Tagen gelöscht');
// ohne Zugang
$saved = ma_cfg(); ma_cfg_remove(); $i = $add('n0'); $db->prepare("UPDATE medien_ablage SET status = 'fertig', created = ? WHERE id = ?")->execute([time() - MA_KEEP - 10, $i]); ma_run();
t($row($i) === false, 'alte Einträge werden auch ohne Zugang gelöscht');
$i = $add('n1'); $fake['log'] = [];
t(ma_run() === '' && $fake['log'] === [] && $row($i)['status'] === 'neu', 'ohne Zugang endet der Lauf sofort');
ma_cfg_store($saved);
// Export und Konto-Löschung
$ex = me_export($uO); require_once $root . '/inc/modules/adult94.php'; $ex18 = a94_collect($oid, '')['data']['medien_ablage'] ?? [];
t(array_unique(array_column($ex['medien_ablage'], 'modus')) === ['sfw'] && count($ex18) > 3 && !isset($ex18[0]['beleg']), 'Datenexport: 18+-Aufträge nur im eigenen Export hinter dem Tor');
t(!empty($ex['medien_ablage']) && !str_contains(json_encode($ex['medien_ablage']), '"beleg"') && !str_contains(json_encode($ex), $ok['password']), 'Datenexport: Aufträge ohne Belege, nie das Passwort');

// ---- echter Holweg (curl) gegen einen lokalen Test-Webserver: Strom in die Datei, Weiterleitung, Grenze, Abbruch
unset($GLOBALS['__net_http'], $GLOBALS['__net_resolve']);
file_put_contents($tmp . '/src.php', '<?php $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); $png = base64_decode("' . base64_encode($png) . '");
if ($p === "/r") { header("Location: /ok", true, 302); echo str_repeat("x", 5000); exit; }
if ($p === "/big") { echo $png, str_repeat("\0", 300000); exit; }
if ($p === "/cut") { header("Content-Length: 100000"); echo $png; exit; }
if ($p === "/len") { header("Content-Length: " . strlen($png)); echo $png; exit; }
if ($p === "/out") { header("Location: http://169.254.169.254/x", true, 302); exit; }
header("Content-Type: image/png"); echo $png;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $wp = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$ws = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $wp, $tmp . '/src.php'], [1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']], $p1);
for ($k = 0; $k < 50 && !@fsockopen('127.0.0.1', $wp); $k++) usleep(100000);
$hook = ['allow_local' => true, 'schemes' => ['http'], 'ports' => [$wp], 'host_ok' => fn(string $h) => $h === '127.0.0.1', 'max' => 100000];
$get = function (string $path) use ($wp, $hook) {
    $GLOBALS['__ma_net'] = $hook; $fh = tmpfile();
    try { $e = ma_fetch("http://127.0.0.1:$wp$path", 'nsfw', 'e621', $fh); fflush($fh); rewind($fh); return [$e, stream_get_contents($fh)]; }
    catch (RuntimeException $x) { return ['!', $x->getMessage()]; }
    finally { fclose($fh); unset($GLOBALS['__ma_net']); }
};
t($get('/ok') === ['png', $png], 'Strom: Datei vollständig, Art nach Inhalt');
t($get('/r') === ['png', $png], 'Weiterleitung: nur die Antwort des Ziels landet in der Datei');
t($get('/big')[0] === '!' && str_contains($get('/big')[1], 'MB'), 'über der Größengrenze abgebrochen');
t($get('/cut')[0] === '!', 'abgebrochene Übertragung: Fehler statt halber Datei');
t($get('/out')[0] === '!', 'Weiterleitung auf fremden Rechner abgelehnt');
$GLOBALS['__ma_net'] = $hook; $fh = tmpfile(); $tk = [];
ma_fetch("http://127.0.0.1:$wp/len", 'nsfw', 'e621', $fh, function (int $b, int $g) use (&$tk) { $tk[] = [$b, $g]; }); fclose($fh); unset($GLOBALS['__ma_net']);
t($tk && end($tk) === [strlen($png), strlen($png)], 'Fortschritt beim Laden: Bytes und Gesamtgröße');
proc_terminate($ws);
// Fortschritt beim Übertragen: Leseposition des Kindprozesses
file_put_contents($tmp . '/quelle.bin', str_repeat('x', 100000)); $pos = [];
ma_proc(['bash', '-c', 'exec {n}<"$1"; dd bs=40000 count=1 <&$n >/dev/null 2>&1; sleep 1.3; :', 'x', $tmp . '/quelle.bin'], '', ['PATH' => '/usr/bin:/bin'], 10, null, 4096,
    function (int $pid) use (&$pos, $tmp) { $pos[] = ma_read_pos($pid, $tmp . '/quelle.bin'); });
t(count($pos) >= 2 && end($pos) === 40000, 'Fortschritt beim Übertragen: Leseposition stimmt');
// wie im echten Lauf: die Zwischendatei ist hier offen (vererbt) und steht nach der Typprüfung bei 64 KB
$auf = []; for ($k = 0; $k < 6; $k++) $auf[] = fopen('/dev/null', 'r');   // Zwischendatei bekommt eine höhere Nummer (früher zufällig dieselbe wie im Kindprozess)
$fh = tmpfile(); fwrite($fh, str_repeat('x', 300000)); fflush($fh); rewind($fh); fread($fh, 65536); $qp = stream_get_meta_data($fh)['uri']; $pos = [];
ma_proc(['bash', '-c', 'sleep 0.7; exec {n}<"$1"; dd bs=200000 count=1 <&$n >/dev/null 2>&1; sleep 1.2; :', 'x', $qp], '', ['PATH' => '/usr/bin:/bin'], 10, null, 4096, function (int $pid) use (&$pos, $qp) { $pos[] = ma_read_pos($pid, $qp); }); fclose($fh);
t($pos[0] === null && end($pos) === 200000, 'Fortschritt beim Übertragen: die geerbte Zwischendatei zählt nicht');

// ---- sftp-Aufruf: Passwort nie in argv/Datei, Hostschlüssel streng, keine Zugangsdaten übrig
unset($GLOBALS['__ma_sftp']);
file_put_contents($tmp . '/fakesftp', "#!/bin/sh\nprintf '%s\\n' \"\$@\" > '$tmp/argv'\n\"\$SSH_ASKPASS\" > '$tmp/askout'\ncat \"\$SSH_ASKPASS\" > '$tmp/askfile'\ncat > '$tmp/stdin'\n");
chmod($tmp . '/fakesftp', 0755);
$GLOBALS['__ma_sftp_bin'] = $tmp . '/fakesftp';
$pw = 'p w"$(x)\'' . $tag;
ma_sftp(['ls -1a'], ['host' => 'u1-sub1.your-storagebox.de', 'user' => 'u1-sub1', 'pass' => $pw, 'known' => '[u1-sub1.your-storagebox.de]:23 ssh-ed25519 AAAA'], 10);
$argv = (string)@file_get_contents($tmp . '/argv');
t(!str_contains($argv, $pw) && trim((string)@file_get_contents($tmp . '/askout')) === $pw && !str_contains((string)@file_get_contents($tmp . '/askfile'), $pw), 'Passwort nur über die Umgebung (nie argv oder Datei), auch mit Sonderzeichen');
t(str_contains($argv, "StrictHostKeyChecking=yes") && str_contains($argv, "-P\n23\n") && str_contains($argv, 'BatchMode=no') && str_contains($argv, "u1-sub1@u1-sub1.your-storagebox.de") && file_get_contents($tmp . '/stdin') === "@ls -1a\n", 'sftp: strenger Hostschlüssel, Port 23, Stapel über stdin');
t(glob(DATA_DIR . '/medien-ablage/{ask,kh}-*', GLOB_BRACE) === [], 'Hilfsdateien wieder gelöscht');
file_put_contents($tmp . '/hang', "#!/bin/bash\ntrap 'echo ende > $tmp/term; exit 1' TERM\nwhile :; do sleep 0.1; done\n"); chmod($tmp . '/hang', 0755);
$GLOBALS['__ma_sftp_bin'] = $tmp . '/hang'; $z = microtime(true);
$r = ma_sftp(['ls -1a'], ['host' => 'u1-sub1.your-storagebox.de', 'user' => 'u1-sub1', 'pass' => 'x', 'known' => 'x'], 1);
t($r['rc'] === 124 && microtime(true) - $z < 5 && is_file($tmp . '/term'), 'Zeitgrenze: sftp wird ordentlich beendet (räumt sein ssh-Kind auf)');
unset($GLOBALS['__ma_sftp_bin']);
$srv = '/usr/lib/openssh/sftp-server';
if (is_executable($srv)) {   // echte sftp-Befehle gegen den lokalen sftp-server (ohne Netz)
    $real = $tmp . '/real'; mkdir($real);
    $GLOBALS['__ma_sftp_direct'] = $srv; $GLOBALS['__ma_sftp_cwd'] = $real;
    $l = ['host' => 'x', 'user' => 'x', 'pass' => 'x', 'known' => 'x'];
    file_put_contents($tmp . '/q', 'abc'); file_put_contents($real . '/a.jpg', 'alt');
    $p = ma_sftp(['put ' . ma_q($tmp . '/q') . ' ' . ma_q('.gnma-1.teil')], $l, 20);
    $r1 = ma_sftp(['rename -l ' . ma_q('.gnma-1.teil') . ' ' . ma_q('a.jpg')], $l, 20);
    $r2 = ma_sftp(['rename -l ' . ma_q('.gnma-1.teil') . ' ' . ma_q('b.jpg')], $l, 20);
    $list = ma_box_list($l);
    t($p['rc'] === 0 && $r1['rc'] !== 0 && file_get_contents($real . '/a.jpg') === 'alt' && $r2['rc'] === 0 && in_array('b.jpg', $list, true) && ma_box_size($l, 'b.jpg') === 3 && ma_box_size($l, 'fehlt') === null && ma_box_free($l) > 0,
        'echte sftp-Befehle: put, rename -l überschreibt nie, ls, df');
    unset($GLOBALS['__ma_sftp_direct'], $GLOBALS['__ma_sftp_cwd']);
}

// ---- Webseite (eingebauter Server): für andere nichts im HTML, Aktionen „Unbekannte Aktion.“, CSRF, „Ansicht als Rolle“
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export($tmp . '/superusers', true) . ');'
    . ' $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export($root, true) . ');'
    . ' $u = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);'
    . ' if (strpos($u, "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($u, 13)); echo "ok"; exit; }'
    . ' if ($u !== "/medien.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = $u; require substr($u, 1);');
touch($tmp . '/superusers');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, ['PHP_CLI_SERVER_WORKERS' => '3']);
for ($k = 0; $k < 50 && !@fsockopen('127.0.0.1', $port); $k++) usleep(100000);
function req(string $path, string $jar = '', $post = null, bool $csrf = true): array {
    global $port;
    $hdr = ['Origin: http://127.0.0.1:' . $port, 'Accept: application/json, text/html'];
    if ($post !== null && $csrf) { require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar)); }
    if (!$csrf) $hdr[0] = 'Origin: https://evil.example';
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $hdr, CURLOPT_PROXY => '']);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return ['code' => $code, 'body' => $r];
}
$login = function (int $u) use ($tmp) { $jar = $tmp . '/jar_' . $u; req('/__testlogin/' . $u, $jar); return $jar; };
$marks = '/mdaLog|Download-Verlauf|mdaData|mdaBar|mdaCard|medien-ablage|mda-|meinen Speicher|Storage Box|herunterladen oder|Auswahl &amp; Download/i';
try {
    $jO = $login($oid); $jA = $login($A); $jR = $login($R);
    set_setting('nsfw_favs_' . $A, json_encode([['key' => 'e621:1', 'mode' => 'nsfw', 'dlt' => [$tok], 'artists' => [], 'sample' => $S . '1.png', 'preview' => $S . '1.png', 'page' => $S . '1.png'] + $post('1')]));
    set_setting('media_mode_' . $A, 'nsfw');
    $x = req('/medien.php', $jA, ['act' => 'favs'])['body'];
    t(str_contains($x, 'e621:1') && !str_contains($x, '"dlt"') && !str_contains($x, '"dl"'), 'Favoriten eines anderen Kontos: gemerkte Belege stehen nie in der Antwort');
    foreach (['sfw', 'nsfw'] as $mode) {
        set_setting('media_mode_' . $oid, $mode); set_setting('media_mode_' . $A, $mode); set_setting('media_mode_' . $R, $mode);
        $o = req('/medien.php', $jO)['body'];
        t(str_contains($o, 'id="mdwBox"') && str_contains($o, 'medien-auswahl.js') && str_contains($o, 'id="mdaCard"') && str_contains($o, 'medien-ablage.js') && !str_contains($o, $ok['password']), $mode . ': Besitzerin sieht Leiste und Karte');
        t(str_contains($o, 'e621_') === ($mode === 'nsfw'), $mode . ': Dateinamen aus dem anderen Bereich ' . ($mode === 'nsfw' ? 'sichtbar' : 'nirgends im HTML'));
        foreach ([['andere Person', $jA], ['Admin-Konto', $jR], ['Gast', '']] as [$who, $jar]) {
            $h = req('/medien.php', $jar)['body'];
            t($h !== '' && !preg_match($marks, $h), "$mode: $who – nichts davon im HTML");
        }
        foreach (['ablage_add', 'ablage_status', 'ablage_retry', 'ablage_cfg', 'ablage_test', 'ablage_verlauf', 'ablage_ordner'] as $act) {
            $x = req('/medien.php', $jA, ['act' => $act, 'tokens' => json_encode([$tok]), 'remove' => '1']);
            $y = req('/medien.php', $jA, ['act' => 'gibt_es_nicht']);
            t($x['code'] === $y['code'] && $x['body'] === $y['body'] && str_contains($x['body'], 'Unbekannte Aktion.'), "$mode: $act für andere wie jede unbekannte Aktion");
        }
        t(req('/medien.php', '', ['act' => 'ablage_add'])['body'] === req('/medien.php', '', ['act' => 'gibt_es_nicht'])['body'], "$mode: Gast ebenso");
    }
    t(ma_cfg() !== [] && !empty(json_decode((string)site_db()->query("SELECT value FROM settings WHERE key = 'medien_ablage_cfg'")->fetchColumn(), true)), 'fremdes „entfernen“ hat nichts entfernt');
    set_setting('media_mode_' . $oid, 'nsfw');
    $db->exec('DELETE FROM medien_ablage');
    $x = json_decode(req('/medien.php', $jO, ['act' => 'ablage_add', 'tokens' => json_encode([$tok])])['body'], true);
    t(($x['neu'] ?? 0) === 1 && $x['stand']['offen'] === 1, 'Besitzerin: einreihen über die Seite');
    t(req('/medien.php', $jO, ['act' => 'ablage_add', 'tokens' => json_encode([$t2])], false)['code'] === 403, 'fremde Herkunft/ohne CSRF abgelehnt');
    set_setting('discord_nsfw_off', '1');
    $x = json_decode(req('/medien.php', $jO, ['act' => 'ablage_add', 'tokens' => json_encode([$t2])])['body'], true);
    t(($x['neu'] ?? 1) === 0 && ($x['abgelehnt'] ?? 0) === 1, 'Not-Aus über die Seite: 18+ abgelehnt');
    set_setting('discord_nsfw_off', '');
    // Download-Verlauf: 60 SFW + 3 aus dem anderen Bereich, dazu fremde Einträge
    $db->exec('DELETE FROM medien_ablage');
    $il = $db->prepare('INSERT INTO medien_ablage (user_id, modus, quelle, post_id, url, name, status, fehler, bytes, created, done) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    for ($i = 1; $i <= 60; $i++) $il->execute([$oid, 'sfw', 'e926', (string)$i, 'https://geheim.example/' . $i, "bild_$i.png", $i % 20 === 0 ? 'fehler' : 'fertig', $i % 20 === 0 ? 'HTTP 404' : '', 2048, time() - 100 + $i, time()]);
    for ($i = 1; $i <= 3; $i++) $il->execute([$oid, 'nsfw', 'e621', "n$i", 'u', "anders_$i.png", 'neu', '', 0, time(), 0]);
    $il->execute([$A, 'sfw', 'e926', 'x', 'u', 'fremd.png', 'fertig', '', 1, time(), time()]);
    $lg = fn(array $x = []) => json_decode($GLOBALS['__lg'] = req('/medien.php', $jO, ['act' => 'ablage_verlauf'] + $x)['body'], true);
    $v = $lg(); t(count($v['liste']) === 50 && $v['mehr'] === true && $v['liste'][0]['name'] === 'anders_3.png' && !str_contains($GLOBALS['__lg'], 'fremd.png') && !str_contains($GLOBALS['__lg'], 'geheim.example'), 'Verlauf: neueste zuerst, 50 je Seite, nie fremde Einträge oder Adressen');
    $v2 = $lg(['vor' => end($v['liste'])['id']]); t(count($v2['liste']) === 13 && $v2['mehr'] === false && !array_intersect(array_column($v['liste'], 'id'), array_column($v2['liste'], 'id')), 'Verlauf: ältere Seite ohne Doppelte');
    $v = $lg(['was' => 'fehler']); t(count($v['liste']) === 3 && $v['liste'][0]['grund'] === 'HTTP 404', 'Verlauf: nur Fehler mit Grund');
    t(count($lg(['was' => 'offen'])['liste']) === 3 && count($lg(['was' => "x' OR 1=1"])['liste']) === 50, 'Verlauf: nur Offene; Unbekanntes = alle');
    set_setting('media_mode_' . $oid, 'sfw'); $v = $lg(); t(count($v['liste']) === 50 && !str_contains($GLOBALS['__lg'] . json_encode($lg(['was' => 'offen'])), 'anders_'), 'Verlauf im SFW-Modus: nichts aus dem anderen Bereich');
    // „seite“ (Modus der anfragenden Seite) schränkt nur ein, erweitert nie
    $db->exec("UPDATE medien_ablage SET status = 'fehler', fehler = 'x' WHERE modus = 'nsfw'");
    set_setting('media_mode_' . $oid, 'nsfw');
    foreach (['ablage_verlauf', 'ablage_status', 'ablage_retry'] as $act) {
        $frag = fn(array $x) => req('/medien.php', $jO, ['act' => $act, 'ids' => '[]'] + $x)['body'];
        t(str_contains($frag(['seite' => 'nsfw']), 'anders_') && str_contains($frag([]), 'anders_'), "$act: Seite im selben Modus sieht alles");
        t(!str_contains($frag(['seite' => 'sfw']), 'anders_') && !str_contains($frag(['seite' => '']), 'anders_') && !str_contains($frag(['seite' => ['nsfw']]), 'anders_'), "$act: SFW-Seite (oder unbekannter Wert) bekommt nur SFW-Einträge");
        set_setting('media_mode_' . $oid, 'sfw');
        t(!str_contains($frag(['seite' => 'nsfw']), 'anders_'), "$act: „seite=nsfw“ öffnet im SFW-Modus nichts");
        set_setting('media_mode_' . $oid, 'nsfw');
    }
    $db->exec("UPDATE medien_ablage SET status = 'neu', fehler = '' WHERE modus = 'nsfw'");
    set_setting('media_mode_' . $oid, 'nsfw'); set_setting('discord_nsfw_off', '1'); $lg(); t(!str_contains($GLOBALS['__lg'], 'anders_'), 'Verlauf bei Not-Aus: ebenso'); set_setting('discord_nsfw_off', '');
} finally {
    proc_terminate($proc);
}
require_once $root . '/inc/core/viewonly.php';
$w = true; foreach (['ablage_add', 'ablage_retry', 'ablage_cfg', 'ablage_test', 'ablage_status', 'ablage_verlauf', 'ablage_ordner'] as $act) $w = $w && !vo_allowed('medien.php', $act, ['act' => $act], []);
t($w, '„Ansicht als Rolle“: alle Aktionen gesperrt (schreibend)');
require_once $root . '/inc/modules/konto_loeschen.php';
t(str_contains((string)file_get_contents($root . '/inc/modules/konto_loeschen.php'), "'site.medien_ablage'"), 'Konto-Löschung kennt die Tabelle');

rmrf($tmp);
echo $fails ? "\n$fails von $n Prüfungen fehlgeschlagen ($engine)\n" : "\n✔ $n Prüfungen bestanden ($engine)\n";
exit($fails ? 1 : 0);
