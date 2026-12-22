<?php
/**
 * Tests für das Statistik-Center (Admin → 📈 Statistik, inc/modules/stats.php) – nur Testdaten, GitHub-Daten aus gefüllten Zwischenspeicher-Dateien (kein Netz).
 *   php tools/tests/stats94_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php my.php tools/tests/stats94_test.php     (MySQL/MariaDB: $GLOBALS['__db_cfg'] vorher setzen, siehe README)
 */
require_once __DIR__ . '/_w94b.php';
require_once $root . '/inc/modules/stats.php';
require_once $root . '/inc/modules/nexusacct.php';
require_once $root . '/inc/modules/clubs.php';
require_once $root . '/inc/modules/market2.php';
require_once $root . '/inc/modules/feedback.php';
require_once $root . '/inc/modules/webapi.php';
require_once $root . '/inc/core/tasks.php';
stc_schema(); mkt_schema(); fb_schema(); wa_schema();

// ---------- Rechte, Aufgabe, Tabelle ----------
t(isset(PERMISSIONS['stats.view']), 'Recht stats.view (' . $engine . ')');
t(isset(TASKS['stats']), 'Aufgabe „stats“');
t(in_array('stats_daily', db_tables($db), true), 'Tabelle stats_daily angelegt');
$src = file_get_contents($root . '/inc/modules/stats.php') . file_get_contents($root . '/inc/admin/w94b_tab.php');
t(!preg_match('/REMOTE_ADDR|client_ip|last_ip/', file_get_contents($root . '/inc/modules/stats.php')), 'Statistik-Modul liest keine IP-Adressen');
t(!preg_match('/curl_|file_get_contents\(\s*[\'"]https?:/', file_get_contents($root . '/inc/modules/stats.php')), 'Statistik-Modul ruft nichts im Netz ab');

// ---------- Bereich (Zeitraum) ----------
$now = strtotime('2026-11-29 12:00:00');
t(stc_range([], $now) === ['2026-10-31', '2026-11-29'], 'Standardzeitraum: 30 Tage bis heute');
t(stc_range(['days' => '7'], $now) === ['2026-11-23', '2026-11-29'], 'Zeitraum 7 Tage');
t(stc_range(['from' => '2026-11-10', 'to' => '2026-11-12'], $now) === ['2026-11-10', '2026-11-12'], 'Zeitraum von/bis');
t(stc_range(['from' => '2026-11-12', 'to' => '2026-11-10'], $now) === ['2026-11-10', '2026-11-12'], 'vertauschte Grenzen werden sortiert');
t(stc_range(['from' => '2020-01-01', 'to' => '2026-11-29'], $now)[0] === '2025-11-29', 'höchstens 366 Tage');
t(stc_range(['from' => 'x', 'to' => '2099-01-01'], $now)[1] === '2026-11-29', 'ungültig/Zukunft wird abgefangen');
t(count(stc_days('2026-11-27', '2026-12-02')) === 6, 'stc_days über Monatsgrenze');

// ---------- Testdaten ----------
$rPlain = $mkrole(['admin.access']); $rSt = $mkrole(['admin.access', 'stats.view']); $rAd = $mkrole(['admin.access', 'stats.view', 'nsfw.view']);
$U = ['plain' => $mkuser('plain', $rPlain), 'st' => $mkuser('st', $rSt), 'ad' => $mkuser('ad', $rAd)];
$d1 = date('Y-m-d', strtotime('-3 days')); $d2 = date('Y-m-d', strtotime('-1 day'));
$db->prepare('UPDATE users SET created_at = ? WHERE id = ?')->execute([$d1 . ' 10:00:00', $U['plain']]);
$db->prepare('UPDATE users SET created_at = ? WHERE id IN (?, ?)')->execute([$d2 . ' 09:00:00', $U['st'], $U['ad']]);
$db->prepare('UPDATE users SET created_at = ? WHERE id NOT IN (?, ?, ?)')->execute(['2020-01-01 00:00:00', $U['plain'], $U['st'], $U['ad']]);
$total = (int)q1('SELECT COUNT(*) FROM users');
$db->prepare('UPDATE users SET last_login = ? WHERE id = ?')->execute([date('Y-m-d H:i:s'), $U['st']]);
$db->exec('DELETE FROM user_sessions');
$ins = $db->prepare('INSERT INTO user_sessions (id, user_id, ip, agent, remember, created, last_seen) VALUES (?, ?, ?, ?, 0, ?, ?)');
$ins->execute(['s1' . $tag, $U['plain'], '203.0.113.9', 'UA', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
$ins->execute(['s2' . $tag, $U['plain'], '203.0.113.9', 'UA', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);   // zweite Sitzung desselben Kontos zählt nicht doppelt
$ins->execute(['s3' . $tag, $U['ad'], '203.0.113.10', 'UA', date('Y-m-d H:i:s', time() - 3 * 86400), date('Y-m-d H:i:s', time() - 3 * 86400)]);
// Releases (Zwischenspeicher)
file_put_contents(DATA_DIR . '/cache/releases_vrc.json', json_encode([
    ['v' => '11.2.0', 'date' => '2026-11-28T10:00:00Z', 'url' => '', 'body' => '', 'pre' => false, 'assets' => [['name' => 'a.exe', 'url' => 'https://github.com/x/a', 'size' => 1, 'sha256' => '', 'downloads' => 40], ['name' => 'b.apk', 'url' => 'https://github.com/x/b', 'size' => 1, 'sha256' => '', 'downloads' => 2]]],
    ['v' => '11.1.0', 'date' => '2026-10-01T10:00:00Z', 'url' => '', 'body' => '', 'pre' => false, 'assets' => [['name' => 'a.exe', 'url' => 'https://github.com/x/a', 'size' => 1, 'sha256' => '', 'downloads' => 7]]]]));
file_put_contents(DATA_DIR . '/cache/releases_bot.json', json_encode([['v' => '2.8.0', 'date' => '2026-11-20T10:00:00Z', 'assets' => [['downloads' => 5]]]]));
// Marktplatz, Rückmeldungen, API
$mi = $db->prepare('INSERT INTO mkt_packages (kind, slug, status, downloads, created) VALUES (?, ?, ?, ?, ?)');
$mi->execute(['plugin', 'p1' . $tag, 'approved', 30, time()]); $mi->execute(['plugin', 'p2' . $tag, 'pending', 0, time()]); $mi->execute(['theme', 't1' . $tag, 'approved', 12, time() - 400 * 86400]);
$fi = $db->prepare('INSERT INTO feedback_items (user_id, kind, product, title, status, created, hold, merged_into) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$fi->execute([$U['plain'], 'idea', 'web', 'Idee A', 'new', time(), 0, 0]); $fi->execute([$U['plain'], 'idea', 'web', 'Idee B', 'done', time(), 0, 0]); $fi->execute([$U['plain'], 'bug', 'web', 'Fehler C', 'planned', time(), 0, 0]);
$fi->execute([$U['plain'], 'idea', 'web', 'Ausgeblendet', 'new', time(), 2, 0]); $fi->execute([$U['plain'], 'idea', 'web', 'Doppelt', 'new', time(), 0, 1]);
$ak = $db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created, last_used, uses) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$ak->execute([$U['plain'], 'k1', 'gnk_aaaa', hash('sha256', 'a' . $tag), 'read', time(), time(), 10]); $ak->execute([$U['plain'], 'k2', 'gnk_bbbb', hash('sha256', 'b' . $tag), 'read', time(), 0, 0]);
// Nexus-Konten, Beiträge, Clubs, 18+
$v = nx_db(); cl_db();
$vi = $v->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, age_until, age_src, banned) VALUES (?, ?, ?, ?, ?, 0)');
$vi->execute(['usr_aaaaaaaa-0000-0000-0000-000000000001', 'A' . $tag, time(), time() + 9999, 'web']); $vi->execute(['usr_aaaaaaaa-0000-0000-0000-000000000002', 'B' . $tag, time(), time() + 9999, 'app']); $vi->execute(['usr_aaaaaaaa-0000-0000-0000-000000000003', 'C' . $tag, time() - 99 * 86400, 0, '']);
$v->prepare("INSERT INTO comm_posts (author, rating, text, created) VALUES (?, 'sfw', 'x', ?)")->execute(['usr_a', time()]);
$v->prepare("INSERT INTO comm_posts (author, rating, text, created) VALUES (?, 'nsfw', 'geheim', ?)")->execute(['usr_a', time()]);
$v->prepare("INSERT INTO clubs (slug, name, owner, created, adult) VALUES (?, 'Normal', 'usr_a', ?, 0)")->execute(['c1' . $tag, time()]);
$v->prepare("INSERT INTO clubs (slug, name, owner, created, adult) VALUES (?, 'Adult', 'usr_a', ?, 1)")->execute(['c2' . $tag, time()]);
$cid1 = (int)$v->query("SELECT id FROM clubs WHERE slug = 'c1" . $tag . "'")->fetchColumn(); $cid2 = (int)$v->query("SELECT id FROM clubs WHERE slug = 'c2" . $tag . "'")->fetchColumn();
$mem = $v->prepare('INSERT INTO club_members (club_id, vrc_id, joined) VALUES (?, ?, ?)');
$mem->execute([$cid1, 'usr_a', time()]); $mem->execute([$cid1, 'usr_b', time()]); $mem->execute([$cid2, 'usr_a', time()]);

// ---------- Auswertung ----------
$from = date('Y-m-d', strtotime('-6 days')); $to = date('Y-m-d');
$d = stc_collect($from, $to, false);
t($d['errors'] === [], 'alle Abschnitte laden ohne Fehler ' . json_encode($d['errors']));
t($d['users']['total'] === $total && $d['users']['new'] === 3 && count($d['users']['series']) === 7, 'Konten: gesamt + neu im Zeitraum + Tagesreihe');
$ser = array_column($d['users']['series'], null, 'day');
t($ser[$d1]['new'] === 1 && $ser[$d2]['new'] === 2 && end($d['users']['series'])['total'] === $total, 'Konten je Tag und kumuliert');
t($d['users']['series'][0]['total'] === $total - 3, 'Kumulierter Stand startet mit den Konten vor dem Zeitraum');
t($d['active']['today'] === 2 && $d['active']['week'] === 3, 'aktiv heute 2 (Sitzungen doppelt zählen nicht, letzter Login zählt), 7 Tage 3 ' . json_encode([$d['active']['today'], $d['active']['week']]));
$s1 = stc_snapshot(); $s2 = stc_snapshot();
t($s1 === $s2 && (int)q1('SELECT COUNT(*) FROM stats_daily WHERE day = ?', [date('Y-m-d')]) === 1, 'Tageszähler: mehrfach am Tag = eine Zeile');
$db->exec("DELETE FROM user_sessions WHERE id LIKE 's%" . $tag . "'"); $db->prepare('UPDATE users SET last_login = NULL')->execute();
$s3 = stc_snapshot();
t($s3['active_day'] === 2, 'Tageswert sinkt im Laufe des Tages nicht');
t(!str_contains(json_encode(q1('SELECT COUNT(*) FROM stats_daily')), 'usr_') && count(db_columns($db, 'stats_daily')) === 5, 'stats_daily enthält nur Zahlen (5 Spalten, keine Konten)');
$dl = array_column($d['downloads'], 'downloads', 'version');
t($dl['11.2.0'] === 42 && $dl['11.1.0'] === 7 && $dl['2.8.0'] === 5, 'Downloads je Version aus dem Zwischenspeicher');
$mk = array_column($d['market']['kinds'], null, 'kind');
t($mk['plugin']['items'] === 2 && $mk['plugin']['live'] === 1 && $mk['plugin']['pending'] === 1 && $mk['plugin']['installs'] === 30 && $d['market']['installs'] === 42 && $d['market']['new'] === 2, 'Marktplatz: Einträge, freigegeben, Installationen, neu');
$fb = array_column($d['feedback']['by_status'], 'n', 'status');
t($fb['new'] === 1 && $fb['done'] === 1 && $fb['planned'] === 1 && $d['feedback']['total'] === 3, 'Rückmeldungen nach Status (ohne ausgeblendete/zusammengeführte)');
t($d['community']['accounts'] === 3 && $d['community']['posts'] === 1 && $d['community']['clubs'] === 1 && $d['community']['club_members'] === 2, 'Community: Beiträge/Clubs/Mitglieder ohne 18+');
t($d['api'] === ['keys' => 2, 'used_in_range' => 1, 'never_used' => 1, 'calls' => 10], 'API-Schlüssel: Anzahl und Nutzung');
t($d['adult_total'] === null, 'ohne 18+-Recht: keine 18+-Zahl');
$da = stc_collect($from, $to, true);
t($da['adult_total'] === 1, 'mit 18+-Recht: genau eine Gesamtzahl (nur über das Profil bestätigte Konten)');
$flat = json_encode($d);
t(!str_contains($flat, 'plain' . $tag) && !str_contains($flat, '203.0.113') && !str_contains($flat, 'usr_aaaa'), 'Auswertung ohne Namen, IP-Adressen oder VRChat-IDs');

// ---------- CSV ----------
$csv = stc_csv($da);
t(str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, '"Bereich";"Zeile"') && str_contains($csv, '"Downloads je Version') && str_contains($csv, '"11.2.0"') === false && str_contains($csv, 'VRC Nexus 11.2.0'), 'CSV: BOM, Kopfzeile, Downloads');
t(str_contains($csv, '18+ ***') && !str_contains(stc_csv($d), '18+'), 'CSV: 18+-Zahl nur mit 18+-Recht');
t(stc_csv_cell('=HYPERLINK("x")') === '"\'=HYPERLINK(""x"")"' && stc_csv_cell('12') === '"12"' && stc_csv_cell('-5') === '"-5"', 'CSV: Formel-Zeichen werden entschärft, Zahlen nicht');

// ---------- Diagramme ----------
$svg = stc_svg_line([1, 5, null, 3, 9], 'Test <b>');
t(str_contains($svg, '<svg') && str_contains($svg, 'role="img"') && !str_contains($svg, '<text') && str_contains($svg, 'Test &lt;b&gt;') && substr_count($svg, '<polyline') === 2, 'SVG: Lücke trennt Linien, kein Text im SVG, Beschriftung maskiert');
t(str_contains(stc_svg_line([], 'leer'), '<svg') && str_contains(stc_svg_line([4], 'ein Punkt'), '<circle'), 'SVG: leer und ein Punkt');
t(str_contains(stc_bars([['<i>x</i>', 5]], 'c'), '&lt;i&gt;x') && !str_contains(stc_bars([['a', 0]], 'c'), 'NAN'), 'Balken: maskiert, Nullwerte ok');

// ---------- Aufgabe ----------
t(str_contains(stc_task(), 'aktiv'), 'Aufgabe stats läuft');

// ---------- HTTP ----------
w94b_server(['admin.php']);
$jP = w94b_login($U['plain']); $jS = w94b_login($U['st']); $jA = w94b_login($U['ad']);
$r = req('/admin.php?tab=stats', $jS);
t($r['code'] === 200 && str_contains($r['body'], 'Statistik-Center') && str_contains($r['body'], 'class="st-svg"') && str_contains($r['body'], '<details class="st-det">') && str_contains($r['body'], 'Tabelle: Konten je Tag'), 'Admin → Statistik mit Recht: Diagramme + Datentabellen');
t(str_contains($r['body'], 'VRC Nexus 11.2.0') && str_contains($r['body'], 'name="from"') && str_contains($r['body'], 'tab=stats&amp;export=1'), 'Seite: Downloads, Zeitraumfilter, CSV-Link');
t(!str_contains($r['body'], '18+ ***') && !str_contains($r['body'], '203.0.113') && !str_contains($r['body'], 'plain' . $tag), 'Seite ohne 18+-Zahl, IP-Adressen, Namen');
$r = req('/admin.php?tab=stats', $jA);
t(str_contains($r['body'], 'Verified 18+ (Gesamt)'), 'mit nsfw.view: genau eine 18+-Gesamtzahl');
$r = req('/admin.php?tab=stats', $jP);
t(!str_contains($r['body'], 'tab=stats') && !str_contains($r['body'], 'class="st-svg"'), 'ohne Recht: Tab nicht sichtbar');
$r = req('/admin.php?tab=stats&export=1', $jP);
t(!str_contains($r['head'], 'text/csv') && !str_contains($r['body'], 'Konten je Tag'), 'CSV ohne Recht: kein Export');
$r = req('/admin.php?tab=stats&export=1&from=' . $from . '&to=' . $to, $jS);
t($r['code'] === 200 && str_contains($r['head'], 'text/csv') && str_contains($r['head'], 'attachment') && str_contains($r['body'], 'Konten je Tag') && !str_contains($r['body'], '18+'), 'CSV mit Recht: Download');
$r = req('/admin.php?tab=stats&from=2026-01-01&to=2026-01-05', $jS);
t($r['code'] === 200 && str_contains($r['body'], '01.01.2026'), 'anderer Zeitraum');
$r = req('/admin.php?tab=stats&from=%27%3Cscript%3E', $jS);
t($r['code'] === 200 && !str_contains($r['body'], '<script>alert'), 'ungültiger Zeitraum wird abgefangen');
w94b_done();
