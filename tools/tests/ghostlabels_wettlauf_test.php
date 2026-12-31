<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLabels unter Gleichzeitigkeit (mehrere PHP-Prozesse, eine Datenbank): Nonce nur einmal, Obergrenze 40, Fassung streng steigend,
 * Annehmen gegen Zurücknehmen gegen Abgleich
 * (was je als „an“ ausgeliefert wurde, behält seine Zeile), Blättern während Änderungen ohne doppelte oder fehlende Paare.
 *   php tools/tests/ghostlabels_wettlauf_test.php     php tools/ci/my.php tools/tests/ghostlabels_wettlauf_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$job = json_decode((string)getenv('GN_LBL_JOB'), true);
$tmp = $job['tmp'] ?? sys_get_temp_dir() . '/gnlbw-' . bin2hex(random_bytes(4));
if (!$job) mkdir($tmp . '/data', 0700, true);
else if ($job['db']) $GLOBALS['__db_cfg'] = $job['db'];
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '203.0.113.95'; $_SERVER['HTTP_HOST'] = 'site-test.de';
$sec = str_repeat('cd', 32);
foreach (['GN_LABELS_SYNC_SECRET' => $sec, 'GN_LABELS_HOST' => 'labels.beispiel.de', 'GN_LABELS_DID' => 'did:plc:llllllllllllllllllllllll'] as $k => $v) $_SERVER[$k] = $v;
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostlabels.php';
$DEF = ['art' => 'selbst', 'zustand' => 'aktiv', 'name_de' => 'Probe', 'name_en' => 'Sample', 'text_de' => 'Selbst gewählt.', 'text_en' => 'Self-selected.'];
$abc = 'abcdefghijklmnopqrstuvwxyz234567';
$did = fn(int $i): string => 'did:plc:' . str_repeat('b', 21) . $abc[intdiv($i, 1024) % 32] . $abc[intdiv($i, 32) % 32] . $abc[$i % 32];
$req = function (string $query, string $nonce) use ($sec): array {
    $z = (string)time();
    return lbl_sync(['REQUEST_METHOD' => 'GET', 'QUERY_STRING' => $query, 'HTTP_X_GN_LABELS_ZEIT' => $z, 'HTTP_X_GN_LABELS_NONCE' => $nonce,
        'HTTP_X_GN_LABELS_SIGNATUR' => hash_hmac('sha256', "GNLS1-REQ\nGET\n/labelsync.php\n$query\n$z\n$nonce", hex2bin($sec))]);
};

if ($job) {   // Kindprozess
    site_db()->query('SELECT 1')->fetchColumn();
    while (microtime(true) < $job['start']) usleep(200);
    $o = [];
    $slot = function (int $k) use ($job): void { while (microtime(true) < $job['start'] + $k * 0.02) usleep(50); };   // beide Seiten treffen dieselbe Zeile
    if ($job['art'] === 'nonce') $o = [$req('', $job['nonce'])[0]];
    elseif ($job['art'] === 'def') { $u = user_load($job['uid']); try { lbl_def_save($u, ['val' => 'neu-' . $abc[$job['i']]] + $DEF, true); $o = ['ok']; } catch (LblError $e) { $o = ['nein']; } }
    elseif ($job['art'] === 'fassung') { $u = user_load($job['uid']); for ($k = 0; $k < 5; $k++) { lbl_def_save($u, ['val' => 'eigen-a', 'name_de' => 'P' . $job['i'] . '-' . $k] + $DEF, false); } }
    elseif ($job['art'] === 'annehmen') for ($k = 0; $k < 120; $k++) { $slot($k); try { lbl_accept($did($k), 'flauschbande', true); $o[] = $k; } catch (LblError $e) { } }
    elseif ($job['art'] === 'zurueck') for ($k = 0; $k < 120; $k++) { $slot($k); usleep($job['i']); lbl_off($did($k), 'flauschbande', 'u:1', 'entzogen'); }
    elseif ($job['art'] === 'abgleich') while (microtime(true) < $job['start'] + 3) {
        [$c, , $b] = $req('', bin2hex(random_bytes(16)));
        if ($c === 200) foreach (json_decode($b, true)['liste'] as $l) if ($l['soll'] === 'an') $o[$l['did']] = 1;
        usleep(3000);
    }
    elseif ($job['art'] === 'wippe') { $o = [0]; while (microtime(true) < $job['start'] + 3) { $k = random_int(0, 4); lbl_q('DELETE FROM lbl_rate'); try { lbl_enable($did($k), 'dj', true); $o[0]++; } catch (LblError $e) { } usleep(random_int(0, 4000)); if (random_int(0, 9)) lbl_off($did($k), 'dj', 'self', 'aus'); else lbl_forget($did($k)); } }
    elseif ($job['art'] === 'verlauf') {   // Folge der Antworten prüfen: „seit“ je Paar nie kleiner, bei Wechsel größer; ausgeliefertes „an“ verschwindet nie wieder
        $last = []; $o = ['abrufe' => 0, 'an' => 0, 'fehler' => []];
        while (microtime(true) < $job['start'] + 3.3) {
            [$c, , $b] = $req('', bin2hex(random_bytes(16))); if ($c !== 200) continue;
            $o['abrufe']++; $now = [];
            foreach (json_decode($b, true)['liste'] as $l) $now[$l['did']] = $l;
            foreach ($last as $d => $l) if (!isset($now[$d])) $o['fehler'][] = 'weg'; elseif ($now[$d]['seit'] < $l['seit'] || ($now[$d]['soll'] !== $l['soll'] && $now[$d]['seit'] === $l['seit'])) $o['fehler'][] = 'seit';
            foreach ($now as $d => $l) { if (!isset($last[$d]) && $l['soll'] === 'aus') $o['aus_zuerst'] = ($o['aus_zuerst'] ?? 0) + 1; if ($l['soll'] === 'an') $o['an']++; }
            $last = $now + $last;
        }
    }
    elseif ($job['art'] === 'aendern') { $i = 0; while (microtime(true) < $job['start'] + 3) { $k = $i++ % 1200; if ($k % 2) lbl_off($did($k), 'dj', 'self', 'aus'); else lbl_enable($did(1200 + $i), 'furry', true); } $o = [$i]; }
    echo json_encode($o);
    exit;
}

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
echo 'Datenbank: ' . (db_is_mysql() ? 'MySQL' : 'SQLite') . "\n";
$db = site_db();
foreach (['lbl_badge', 'lbl_badge_def', 'lbl_nonce', 'lbl_rate', 'lbl_log', 'lbl_person'] as $tb) lbl_q('DELETE FROM ' . $tb);
$owner = (int)($db->query('SELECT MIN(id) FROM users')->fetchColumn() ?: 0) ?: auth_create('besitzerin', 'Test-Passwort-123!', 1, 'Besitzerin');
$o = user_load($owner);
/** Aufträge gleichzeitig starten → Ergebnisse */
$start = fn(array $jobs): array => array_map(function (array $j) use ($tmp) {
    static $at = 0.0; if ($at < microtime(true) + 0.3) $at = microtime(true) + 1.2;
    $env = getenv() + []; $env['GN_LBL_JOB'] = json_encode($j + ['tmp' => $tmp, 'start' => $at, 'db' => db_is_mysql() ? db_config() : null]);
    $p = proc_open([PHP_BINARY, __FILE__], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, $env);
    return [$p, $pipes[1]];
}, $jobs);
$wait = fn(array $ps): array => array_map(function ($p) { $s = stream_get_contents($p[1]); proc_close($p[0]); return json_decode($s, true) ?? ['Fehler: ' . substr($s, 0, 300)]; }, $ps);

// Nonce: genau eine von acht gleichzeitigen Anfragen gewinnt
$r = array_merge(...$wait($start(array_fill(0, 8, ['art' => 'nonce', 'nonce' => str_repeat('7', 32)]))));
sort($r);
t($r === [200, 403, 403, 403, 403, 403, 403, 403], 'gleiche Nonce gleichzeitig: einmal 200, sonst 403 ' . json_encode($r));

// Obergrenze: 39 vorhanden, acht gleichzeitig neu
for ($i = 0; $i < 26; $i++) lbl_def_save($o, ['val' => 'eigen-' . $abc[$i]] + $DEF, true);
for ($i = 0; $i < 13; $i++) lbl_def_save($o, ['val' => 'mehr-' . $abc[$i]] + $DEF, true);
$f0 = (int)$db->query("SELECT value FROM settings WHERE key = 'lbl_fassung'")->fetchColumn();
$r = array_merge(...$wait($start(array_map(fn($i) => ['art' => 'def', 'i' => $i, 'uid' => $owner], range(0, 7)))));
t(count(array_keys($r, 'ok')) === 1 && count(array_keys($r, 'nein')) === 7 && count(lbl_custom()) === LBL_MAX_CUSTOM, 'Obergrenze 40 auch gleichzeitig ' . json_encode($r));

// Fassung: 40 Änderungen aus acht Prozessen in kurzer Zeit = mindestens 40 höher
$f1 = (int)$db->query("SELECT value FROM settings WHERE key = 'lbl_fassung'")->fetchColumn();
$r = $wait($start(array_map(fn($i) => ['art' => 'fassung', 'i' => $i, 'uid' => $owner], range(0, 7))));
$f2 = (int)$db->query("SELECT value FROM settings WHERE key = 'lbl_fassung'")->fetchColumn();
t($f1 > $f0 && $f2 >= $f1 + 40 && $r === array_fill(0, 8, []), "Fassung steigt je Änderung ($f0 → $f1 → $f2)" . ($r === array_fill(0, 8, []) ? '' : json_encode($r)));

// Annehmen gegen Zurücknehmen gegen Abgleich: was je als „an“ ausgeliefert wurde, behält seine Zeile (sonst käme nie ein „aus“)
for ($i = 0; $i < 120; $i++) lbl_q("INSERT INTO lbl_badge (did, val, state, source, changed_at, invite_expires) VALUES (?, 'flauschbande', 'invited', 'grant', ?, ?)", [$did($i), time(), time() + 9999]);
[$an, , , $sent] = $wait($start([['art' => 'annehmen'], ['art' => 'zurueck', 'i' => 2000], ['art' => 'zurueck', 'i' => 9000], ['art' => 'abgleich']]));
$weg = array_filter(array_keys($sent), fn($d) => !isset(lbl_badges((string)$d)['flauschbande']));
$rest = lbl_all("SELECT did FROM lbl_badge WHERE state = 'off' AND sent_at = 0");
t(!$weg && !$rest && count($an) > 0, count($an) . ' angenommen, ' . count($sent) . ' als „an“ ausgeliefert, ' . count($weg) . ' Zeilen verloren, ' . count($rest) . ' Reste');

// Schnelles An/Aus aus drei Prozessen gegen den Abgleich
lbl_q('DELETE FROM lbl_badge');
[$a1, $a2, $a3, $v] = $wait($start([['art' => 'wippe'], ['art' => 'wippe'], ['art' => 'wippe'], ['art' => 'verlauf']]));
t(($v['fehler'] ?? ['?']) === [] && ($v['an'] ?? 0) > 0, 'An/Aus im Wechsel: ' . ($a1[0] + $a2[0] + $a3[0]) . ' Wechsel, ' . json_encode($v));
// Uhr springt zurück: „seit“ steigt trotzdem
$X = $did(900); $hi = lbl_ms() + 86400000;
lbl_q("INSERT INTO lbl_badge (did, val, state, sent_at, seit) VALUES (?, 'dj', 'on', 1, ?)", [$X, $hi]);
lbl_off($X, 'dj', 'self', 'aus'); $s1 = (int)lbl_badges($X)['dj']['seit']; lbl_enable($X, 'dj', true); $s2 = (int)lbl_badges($X)['dj']['seit'];
t($s1 === $hi + 1 && $s2 === $hi + 2, 'zurückgestellte Uhr: „seit“ steigt um 1');

// Blättern, während Abzeichen dazukommen und ausgehen
lbl_q('DELETE FROM lbl_badge');
$db->beginTransaction();
for ($i = 0; $i < 1200; $i++) lbl_q("INSERT INTO lbl_badge (did, val, state, sent_at, seit) VALUES (?, 'dj', 'on', 1, 1)", [$did($i)]);
$db->commit();
$ps = $start([['art' => 'aendern'], ['art' => 'aendern']]);
usleep(1300000);
$runs = 0; $dup = 0; $miss = 0; $end = microtime(true) + 2;
while (microtime(true) < $end) {
    $q = ''; $seen = [];
    do {
        [$c, , $b] = $req($q, bin2hex(random_bytes(16))); $j = json_decode($b, true);
        if ($c !== 200) { $miss++; break; }
        foreach ($j['liste'] as $l) { $k = $l['did'] . ' ' . $l['val']; if (isset($seen[$k])) $dup++; $seen[$k] = 1; }
        $q = $j['vollstaendig'] ? '' : 'nach=' . $j['weiter'];
        usleep(20000);
    } while ($q !== '');
    for ($i = 0; $i < 1200; $i++) if (!isset($seen[$did($i) . ' dj'])) $miss++;
    $runs++;
}
$r = $wait($ps);
t($runs > 0 && $dup === 0 && $miss === 0 && is_int($r[0][0] ?? null) && $r[0][0] > 20, "Blättern bei laufenden Änderungen: $runs Abrufe, $dup doppelt, $miss fehlend, " . json_encode($r) . ' Änderungen');

echo $fails ? "$fails von $n fehlgeschlagen\n" : "Alle $n Tests bestanden\n";
exit($fails ? 1 : 0);
