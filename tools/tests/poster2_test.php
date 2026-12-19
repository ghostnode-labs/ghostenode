<?php
/**
 * Tests für Poster 2.0 (9.3): Gruppen-Freigaben (Rolle / Nexus-Club), Zeitplan-Kalender mit Konflikten, Statistik (Zähler ohne IP) – nur Testdaten.
 *   php tools/tests/poster2_test.php                 (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/poster2_test.php          (gegen ein lokales Test-MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen)
 * Startet kurz einen eingebauten PHP-Server (127.0.0.1, freier Port) für poster.php und p.php. NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnps2-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$cfg = $GLOBALS['__db_cfg'] ?? null;
require __DIR__ . '/../../inc/core/pages.php';
require __DIR__ . '/../../inc/modules/posters.php';
require __DIR__ . '/../../inc/modules/clubs.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
$db = ps_db(); $sdb = site_db();
$tag = bin2hex(random_bytes(3));
foreach (['ps_groups' => '1', 'ps_group_cap' => '0', 'ps_quota_mb' => '0'] as $k => $v) set_setting($k, $v);

// ---------- Migration 2 ----------
t((int)$db->query('PRAGMA user_version')->fetchColumn() >= 2, 'Migration 2 gelaufen (' . $engine . ')');
t(count(array_intersect(['hits_idx', 'slot_group_acl'], db_tables($db))) === 2 && in_array('vrc', db_columns($db, 'hits'), true), 'Tabellen hits_idx, slot_group_acl und Spalte hits.vrc');
$hc = db_columns($db, 'hits'); sort($hc);
t($hc === ['day', 'n', 'slot_id', 'vrc'] && !array_diff(db_columns($db, 'hits_idx'), ['slot_id', 'day', 'idx', 'n']), 'Zähler speichern nur Slot, Tag, Anzahl – keine IP, kein Benutzer-Agent');

// ---------- Rollen, Benutzer, Clubs ----------
$mkrole = function (string $name, array $perms) use ($sdb, $tag) { $sdb->prepare('INSERT INTO roles (name) VALUES (?)')->execute([$name . $tag]); $id = (int)$sdb->lastInsertId(); foreach ($perms as $p) $sdb->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$rEdit = $mkrole('PsEd', ['posters.view', 'posters.upload', 'posters.edit']);
$rCrew = $mkrole('PsCrew', []);   // Rolle ohne Poster-Rechte
$rNone = $mkrole('PsNone', []);
$U = ['own' => auth_create('own' . $tag, 'Test-Passwort-123!', $rEdit, 'Owner'), 'crew' => auth_create('crew' . $tag, 'Test-Passwort-123!', $rCrew, 'Crew'),
      'club' => auth_create('club' . $tag, 'Test-Passwort-123!', $rNone, 'Clubber'), 'stranger' => auth_create('str' . $tag, 'Test-Passwort-123!', $rNone, 'Fremd')];
$user = fn(string $k) => user_load($U[$k]);
$vdb = db_get('vrchat'); cl_db();
$vid = fn(string $k) => 'usr_' . substr(md5($k . $tag), 0, 8) . '-1111-2222-3333-' . substr(md5($tag . $k), 0, 12);
foreach (['own', 'club'] as $k) $vdb->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, cookies, connected_at) VALUES (?, ?, ?, ?, ?)')->execute([$U[$k], $vid($k), ucfirst($k), '', time()]);
$mkclub = function (string $slug, int $adult) use ($vdb, $tag) { $vdb->prepare("INSERT INTO clubs (slug, name, owner, created, adult) VALUES (?, ?, 'usr_x', ?, ?)")->execute([$slug . $tag, 'Club ' . $slug, time(), $adult]); return (int)$vdb->lastInsertId(); };
$cA = $mkclub('a', 0); $cX = $mkclub('x', 1);   // x = 18+-Club
foreach ([[$cA, 'club', 'member'], [$cA, 'own', 'owner'], [$cX, 'club', 'member']] as [$c, $k, $r]) $vdb->prepare("INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, ?, 'active', ?)")->execute([$c, strtolower($vid($k)), $r, time()]);

// Slot + Bilder (direkt, ohne Sitzung)
$t0 = time();
$db->prepare('INSERT INTO slots (slug, title, owner, visibility, mode, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute(['ps2-' . $tag, 'Bühne', $U['own'], 'users', 'schedule', $t0, $t0]);
$sid = (int)$db->lastInsertId();
$slot = ps_slot($sid);
$png = function (int $r) { $im = imagecreatetruecolor(64, 32); imagefill($im, 0, 0, imagecolorallocate($im, $r, 90, 140)); ob_start(); imagepng($im); return (string)ob_get_clean(); };
$i1 = ps_image_add($slot, $png(10), 'upload', ['owner' => $U['own'], 'title' => 'Abend']);
$i2 = ps_image_add($slot, $png(200), 'upload', ['owner' => $U['own'], 'title' => 'Party']);

// ---------- Gruppen-Freigaben ----------
t(ps_slot_level($slot, $user('crew')) === 'none' && ps_slot_level($slot, $user('club')) === 'none', 'ohne Freigabe: Rolle ohne Poster-Rechte und Club-Mitglied sehen nichts');
$db->prepare('INSERT INTO slot_group_acl (slot_id, kind, ref, level, created) VALUES (?, ?, ?, ?, ?)')->execute([$sid, 'role', $rCrew, 'upload', time()]);
$db->prepare('INSERT INTO slot_group_acl (slot_id, kind, ref, level, created) VALUES (?, ?, ?, ?, ?)')->execute([$sid, 'club', $cA, 'view', time()]);
unset($GLOBALS['__ps_gacl']);
t(ps_slot_level($slot, $user('crew')) === 'upload', 'Rolle freigegeben (Hochladen): Mitglied der Rolle darf hochladen');
t(ps_slot_level($slot, $user('club')) === 'view', 'Club freigegeben (Ansehen): Club-Mitglied (über VRChat-Konto) sieht den Slot');
t(ps_slot_level($slot, $user('stranger')) === 'none' && ps_slot_level($slot, null) === 'none', 'Fremde und Gäste sehen weiter nichts');
t(ps_image_level($i1, $slot, $user('club')) === 'view' && ps_image_level($i1, $slot, $user('stranger')) === 'none', 'Bilder („für Angemeldete“) für Club-Mitglieder sichtbar, für Fremde nicht');
set_setting('ps_group_cap', '1');
t(ps_slot_level($slot, $user('crew')) === 'none', 'Admin-Schalter „durch Rollenrechte begrenzen“: ohne Poster-Rolle keine Wirkung');
set_setting('ps_group_cap', '0');
set_setting('ps_groups', '0');
t(ps_slot_level($slot, $user('crew')) === 'none', 'Gruppen-Freigaben ausgeschaltet: keine Wirkung');
set_setting('ps_groups', '1');
// 18+-Club und „Verwalten“ über Gruppen werden nie wirksam
$db->prepare('DELETE FROM slot_group_acl WHERE slot_id = ?')->execute([$sid]);
$db->prepare('INSERT INTO slot_group_acl (slot_id, kind, ref, level, created) VALUES (?, ?, ?, ?, ?)')->execute([$sid, 'club', $cX, 'edit', time()]);
$db->prepare('INSERT INTO slot_group_acl (slot_id, kind, ref, level, created) VALUES (?, ?, ?, ?, ?)')->execute([$sid, 'role', $rCrew, 'manage', time()]);
unset($GLOBALS['__ps_gacl']);
t(ps_slot_level($slot, $user('club')) === 'none', '18+-Club: Freigabe wirkt nie (NSFW-Trennung)');
t(ps_slot_level($slot, $user('crew')) === 'none', '„Verwalten“ lässt sich über Gruppen nicht vergeben');
t(ps_club_ok($cX) === null && ps_club_ok($cA) !== null, '18+-Club ist für Freigaben nicht wählbar');
$opt = ps_group_options($user('club'));
t(!in_array($cX, array_column($opt['clubs'], 'id'), true) && in_array($cA, array_column($opt['clubs'], 'id'), true), 'Auswahl zeigt eigene Clubs, nie 18+-Clubs');
$db->prepare('DELETE FROM slot_group_acl WHERE slot_id = ?')->execute([$sid]); unset($GLOBALS['__ps_gacl']);

// ---------- Zählen ----------
t(ps_is_vrc_agent('UnityPlayer/2022.3.22f1-DWR (UnityWebRequest/1.0, libcurl/8.5.0-DEV)') && !ps_is_vrc_agent('Mozilla/5.0 (Windows NT 10.0) Firefox/140.0'), 'VRChat/Unity am Programm-Kennzeichen erkannt');
ps_count($sid, null, 'UnityPlayer/2022.3.22f1 (UnityWebRequest/1.0)');
ps_count($sid, null, 'UnityPlayer/2022.3.22f1 (UnityWebRequest/1.0)');
ps_count($sid, null, 'Mozilla/5.0 Firefox/140.0');
ps_count($sid, 1, 'UnityPlayer/2022.3.22f1');
$h = $db->query('SELECT n, vrc FROM hits WHERE slot_id = ' . $sid)->fetch();
$hi = $db->query('SELECT idx, n FROM hits_idx WHERE slot_id = ' . $sid)->fetchAll();
t((int)$h['n'] === 4 && (int)$h['vrc'] === 3 && (int)ps_slot($sid)['hits'] === 4, 'Zähler: 4 Abrufe, davon 3 aus VRChat (ein Upsert je Zähler)');
t(count($hi) === 1 && (int)$hi[0]['idx'] === 1 && (int)$hi[0]['n'] === 1, 'feste Adresse ?i=1 eigener Zähler');
$db->prepare('INSERT INTO hits (slot_id, day, n, vrc) VALUES (?, ?, ?, ?)')->execute([$sid, date('Y-m-d', time() - 3 * 86400), 7, 5]);
$db->prepare('INSERT INTO hits (slot_id, day, n, vrc) VALUES (?, ?, ?, ?)')->execute([$sid, date('Y-m-d', time() - 40 * 86400), 99, 0]);
$sd = ps_stats_data(30, 0, $user('own'));
t($sd['total'] === 11 && $sd['vrc'] === 8 && count($sd['series']) === 30 && end($sd['series'])['day'] === date('Y-m-d'), 'Statistik: 30 Tage lückenlos, ältere Abrufe nicht mitgezählt');
t(ps_stats_data(30, 0, $user('stranger'))['count'] === 0 && ps_stats_data(30, 0, $user('stranger'))['total'] === 0, 'Statistik nur für Slots mit „Bearbeiten“');
$err = ''; try { ps_stats_data(30, $sid, $user('club')); } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
t($err !== '', 'Statistik eines fremden Slots wird abgelehnt');
t(ps_stats_data(7, $sid, $user('own'))['idx'] === [['idx' => 1, 'n' => 1]], 'Statistik je Slot zeigt die festen Adressen');
$db->prepare('INSERT INTO hits_idx (slot_id, day, idx, n) VALUES (?, ?, ?, ?)')->execute([$sid, date('Y-m-d', time() - 120 * 86400), 2, 5]);
t(ps_prune_hits() === 1 && (int)$db->query('SELECT COUNT(*) FROM hits_idx WHERE slot_id = ' . $sid)->fetchColumn() === 1 && (int)$db->query('SELECT COUNT(*) FROM hits WHERE slot_id = ' . $sid)->fetchColumn() === 3, 'Aufräumen: alte ?i=N-Zähler (> 90 Tage) weg, Tageszähler bleiben');

// ---------- Zeitplan & Konflikte ----------
$day = strtotime('tomorrow 18:00');
$db->prepare('UPDATE images SET start_at = ?, end_at = ? WHERE id = ?')->execute([$day, $day + 4 * 3600, (int)$i1['id']]);
$db->prepare('UPDATE images SET start_at = ?, end_at = ? WHERE id = ?')->execute([$day + 2 * 3600, $day + 6 * 3600, (int)$i2['id']]);
$sc = ps_schedule(strtotime('today'), strtotime('today') + 7 * 86400, 0, $user('own'));
$ov = array_values(array_filter($sc['conflicts'], fn($c) => $c['type'] === 'overlap'));
t(count($sc['items']) === 2 && count($ov) === 1 && $ov[0]['a'] === (int)$i2['id'] && $ov[0]['b'] === (int)$i1['id'] && $ov[0]['from'] === $day + 2 * 3600 && $ov[0]['to'] === $day + 4 * 3600,
  'Überschneidung im Modus „Nach Zeitplan“: Konflikt mit Zeitraum, späteres „Zeigen ab“ gewinnt');
$db->prepare("UPDATE slots SET mode = 'rotate' WHERE id = ?")->execute([$sid]);
t(!ps_schedule(strtotime('today'), strtotime('today') + 7 * 86400, 0, $user('own'))['conflicts'], 'Rotation: Überschneidung ist kein Konflikt');
$db->prepare("UPDATE slots SET mode = 'fixed' WHERE id = ?")->execute([$sid]);
$fx = ps_schedule(strtotime('today'), strtotime('today') + 7 * 86400, 0, $user('own'))['conflicts'];
t(count($fx) === 1 && $fx[0]['type'] === 'mode', 'Festes Bild + Zeitfenster: Hinweis auf den Modus');
$db->prepare("UPDATE slots SET mode = 'schedule' WHERE id = ?")->execute([$sid]);
t(ps_schedule(strtotime('today'), strtotime('today') + 7 * 86400, 0, $user('stranger'))['items'] === [], 'Kalender zeigt Fremden nichts');
$bad = false; try { ps_schedule(time(), time() + 200 * 86400, 0, $user('own')); } catch (InvalidArgumentException $e) { $bad = true; }
t($bad, 'Kalender: Zeitraum über 100 Tage abgelehnt');
$serve = fn() => (function () use ($sid) { $GLOBALS['__t'] = time(); return ps_pick(ps_slot($sid)); })();
$db->prepare('UPDATE images SET start_at = ?, end_at = ? WHERE id = ?')->execute([time() - 60, time() + 3600, (int)$i1['id']]);
$db->prepare('UPDATE images SET start_at = ?, end_at = ? WHERE id = ?')->execute([time() - 30, time() + 3600, (int)$i2['id']]);
t((int)$serve()['id'] === (int)$i2['id'], 'Auslieferung unverändert: in der Überschneidung zeigt p.php das spätere „Zeigen ab“');

// ---------- HTTP: poster.php / p.php ----------
file_put_contents($tmp . '/cfg.json', json_encode($cfg));
$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); $c = json_decode(file_get_contents(' . var_export($tmp . '/cfg.json', true) . '), true); if ($c) $GLOBALS["__db_cfg"] = $c; chdir(' . var_export(realpath(__DIR__ . '/../..'), true) . ');'
    . ' if (strpos($_SERVER["REQUEST_URI"], "/__testlogin/") === 0) { require "inc/core/pages.php"; require "tools/tests/_2fa.php"; test_2fa_login((int)substr($_SERVER["REQUEST_URI"], 13)); echo "ok"; exit; }'
    . ' $p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); if (strpos($p, "/p.php") === 0) { $_SERVER["PATH_INFO"] = substr($p, 6); $_SERVER["SCRIPT_NAME"] = "/p.php"; require "p.php"; exit; } require "poster.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function req(string $path, string $jar = '', ?array $post = null, array $hdr = []): array {
    global $port;
    require_once __DIR__ . '/_csrf.php'; $hdr = array_merge($hdr, test_csrf_hdr($jar));   // 9.4: CSRF-Token der Sitzung
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    if ($jar !== '') curl_setopt_array($ch, [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs), 'json' => json_decode(substr($r, $hs), true)];
}
$login = function (string $k) use ($U, $tmp) { $jar = $tmp . '/jar_' . $k; @unlink($jar); req('/__testlogin/' . $U[$k], $jar); return $jar; };
$same = ['Origin: http://127.0.0.1:' . $port];
try {
    $jo = $login('own'); $jc = $login('club'); $jw = $login('crew');
    // p.php bleibt wie bisher und zählt
    $before = (int)$db->query('SELECT n FROM hits WHERE slot_id = ' . $sid . " AND day = '" . date('Y-m-d') . "'")->fetchColumn();
    $r = req('/p.php/ps2-' . $tag . '.png', '', null, ['User-Agent: UnityPlayer/2022.3.22f1 (UnityWebRequest/1.0)']);
    $r2 = req('/p.php/ps2-' . $tag . '.png?i=0', '', null, ['User-Agent: Mozilla/5.0']);
    $st = $db->prepare('SELECT n, vrc FROM hits WHERE slot_id = ? AND day = ?'); $st->execute([$sid, date('Y-m-d')]); $after = $st->fetch(); $st->closeCursor();
    $st = $db->prepare('SELECT n FROM hits_idx WHERE slot_id = ? AND day = ? AND idx = 0'); $st->execute([$sid, date('Y-m-d')]); $i0 = (int)$st->fetchColumn(); $st->closeCursor();
    t($r['code'] === 200 && stripos($r['head'], 'Content-Type: image/png') !== false && $r2['code'] === 200, 'p.php liefert weiter PNG (Hauptadresse und ?i=0)');
    t((int)$after['n'] === $before + 2 && (int)$after['vrc'] === 4 && $i0 === 1, 'p.php zählt Abrufe (VRChat erkannt, ?i=0 getrennt)');
    // Kalender + Statistik über die Schnittstelle
    $a = req('/poster.php?api=schedule&from=' . strtotime('today') . '&to=' . (strtotime('today') + 7 * 86400), $jo);
    t($a['code'] === 200 && count($a['json']['items'] ?? []) === 2, 'api=schedule (GET) für den Besitzer');
    t(req('/poster.php?api=schedule&from=1&to=2')['code'] === 400, 'api=schedule ohne Anmeldung abgelehnt');
    $s = req('/poster.php?api=stats&days=30&slot=' . $sid, $jo);
    t($s['code'] === 200 && ($s['json']['total'] ?? 0) >= 13 && count($s['json']['series']) === 30, 'api=stats liefert 30 Tage');
    t(req('/poster.php?api=stats&slot=' . $sid, $jc)['code'] === 400, 'api=stats für fremden Slot abgelehnt');
    // Gruppen teilen über die Schnittstelle
    $g = req('/poster.php?api=group_set', $jo, ['id' => $sid, 'kind' => 'club', 'ref' => $cA, 'level' => 'upload'], $same);
    t($g['code'] === 200 && ($g['json']['groups'][0]['level'] ?? '') === 'upload', 'Besitzer teilt den Slot mit seinem Club (Hochladen)');
    t(req('/poster.php?api=group_set', $jo, ['id' => $sid, 'kind' => 'club', 'ref' => $cX, 'level' => 'view'], $same)['code'] === 400, '18+-Club: Teilen abgelehnt');
    t(req('/poster.php?api=group_set', $jo, ['id' => $sid, 'kind' => 'role', 'ref' => $rCrew, 'level' => 'manage'], $same)['code'] === 400, '„Verwalten“ für Gruppen abgelehnt');
    t(req('/poster.php?api=group_set', $jc, ['id' => $sid, 'kind' => 'role', 'ref' => $rCrew, 'level' => 'view'], $same)['code'] === 400, 'Club-Mitglied (Hochladen) darf nicht weiter teilen');
    t(req('/poster.php?api=group_set', $jo, ['id' => $sid, 'kind' => 'role', 'ref' => $rCrew, 'level' => 'view'], ['Origin: http://evil.example'])['code'] === 400, 'fremde Herkunft abgelehnt');
    $sl = req('/poster.php?api=slot&id=' . $sid, $jc);
    t($sl['code'] === 200 && ($sl['json']['slot']['level'] ?? '') === 'upload' && !isset($sl['json']['groups']), 'Club-Mitglied sieht den Slot mit Stufe Hochladen (ohne Freigabe-Liste)');
    // Hochladen als Club-Mitglied: Bild wartet (nicht aktiv) – Freigabe-Ablauf bleibt
    $ch = curl_init('http://127.0.0.1:' . $port . '/poster.php?api=upload');
    $f = $tmp . '/up.png'; file_put_contents($f, $png(120));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_HTTPHEADER => array_merge($same, test_csrf_hdr($jc)), CURLOPT_COOKIEFILE => $jc, CURLOPT_POSTFIELDS => ['id' => $sid, 'activate' => '1', 'files[]' => new CURLFile($f, 'image/png', 'club.png')]]);
    $up = json_decode((string)curl_exec($ch), true); curl_close($ch);
    $act = (int)$db->query('SELECT active_image FROM slots WHERE id = ' . $sid)->fetchColumn();
    t(($up['added'] ?? 0) === 1 && $act !== 0 && $act !== (int)$db->query("SELECT MAX(id) FROM images WHERE slot_id = " . $sid)->fetchColumn(), 'Club-Upload landet im Slot, wird aber nicht sofort aktiv (Bearbeiten-Recht schaltet frei)');
    // Einplanen
    $p = req('/poster.php?api=plan', $jo, ['id' => $sid, 'img' => (int)$i1['id'], 'start_at' => date('c', $day), 'end_at' => date('c', $day - 3600)], $same);
    t($p['code'] === 400 && str_contains((string)($p['json']['error'] ?? ''), 'nach'), 'Einplanen: Ende vor Anfang abgelehnt');
    $p = req('/poster.php?api=plan', $jo, ['id' => $sid, 'img' => (int)$i1['id'], 'start_at' => date('c', $day + 86400), 'end_at' => date('c', $day + 86400 + 3600)], $same);
    t($p['code'] === 200 && (int)ps_image((int)$i1['id'])['start_at'] === $day + 86400, 'Einplanen (wie Ziehen im Kalender): Zeitfenster gespeichert');
    t(req('/poster.php?api=plan', $jc, ['id' => $sid, 'img' => (int)$i2['id'], 'start_at' => date('c', $day), 'end_at' => ''], $same)['code'] === 400, 'Club-Mitglied darf fremde Bilder nicht einplanen');
    t(req('/poster.php?api=plan', $jw, ['id' => $sid, 'img' => (int)$i2['id'], 'start_at' => date('c', $day), 'end_at' => ''], $same)['code'] === 400, 'Rolle ohne Freigabe darf nichts einplanen');
    $page = req('/poster.php', $jo);
    t($page['code'] === 200 && str_contains($page['body'], 'id="psPlan"') && str_contains($page['body'], 'id="psStats"'), 'poster.php zeigt Zeitplan- und Statistik-Ansicht für Angemeldete');
    t(!str_contains(req('/poster.php')['body'], 'id="psPlan"'), 'Gäste sehen keine Zeitplan-/Statistik-Ansicht');
} finally {
    proc_terminate($proc);
    if ($fails) echo "--- Server-Log ---\n" . @file_get_contents($tmp . '/srv.log');
}
echo ($fails ? "\n✖ $fails von $n fehlgeschlagen ($engine)\n" : "\n✔ $n Tests bestanden ($engine)\n");
exit($fails ? 1 : 0);
