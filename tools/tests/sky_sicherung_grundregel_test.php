<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Grundregel der Bluesky-Sicherung über viele zufällige Abläufe (fester Zufallswert), mit DREI Konten in einem Ordner („Mein Konto“, ein
 * weiteres mit und eines ohne Bilder) – sie gilt je Konto, und was bei einem Konto geschieht, löscht nie etwas bei einem anderen.
 *   Es wird NIE ein Stand oder Bild/Video gelöscht, solange nicht ein unversehrter, nicht geschrumpfter NEUERER Stand desselben Kontos da ist
 *   und die Aufbewahrungsfrist abgelaufen ist. Einzige Ausnahmen: „Alles löschen“ und „Das war Absicht“.
 * Ereignisse: Konto wächst, wird geleert oder teilweise geleert, Dateien werden verfälscht, stand.json fehlt, Grenze bzw. Platte voll, Server
 * fällt ganz oder teilweise aus, Uhr springt, harter Abbruch (kill) an beliebiger Stelle. Nur Attrappen, kein Netz, keine Datenbank.
 *   php tools/tests/sky_sicherung_grundregel_test.php [Anzahl Abläufe] [Startwert]      oder GN_SKY_ABLAEUFE=1000 (Vorgabe 100)
 * Benutzt keine Datenbank – im MySQL-Durchlauf (tools/ci/my.php) wird er übersprungen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (isset($GLOBALS['__db_cfg'])) { echo "übersprungen: ohne Datenbank, läuft im SQLite-Durchlauf\n"; exit(0); }
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnskg-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);
require $root . '/inc/modules/sky_sicherung.php';
require __DIR__ . '/lib/skys_fake.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

$KEYS = ['ich' => 'did:plc:' . str_repeat('a', 24), 'mit' => 'did:plc:' . str_repeat('b', 24), 'ohne' => 'did:plc:' . str_repeat('c', 24)];
$ID = ['ich' => '', 'mit' => skys_id($KEYS['mit']), 'ohne' => skys_id($KEYS['ohne'])];
$keyOf = function (string $url) use ($KEYS): string { foreach ($KEYS as $k => $d) if (str_contains(urldecode($url), $d)) return $k; return ''; };
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = fn(string $m, string $url) => ['code' => 200, 'headers' => [], 'body' => json_encode(['id' => $KEYS[$keyOf($url)] ?? '', 'alsoKnownAs' => [], 'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => 'https://pds.example.org']]])];
$GLOBALS['__skys_sleep'] = function (float $s) {};
$W = []; $kill = -1;
$GLOBALS['__sky_http'] = function (string $url) use (&$W, &$kill, $keyOf) {
    if ($kill >= 0 && $kill-- === 0) posix_kill(posix_getpid(), 9);
    $S = $W[$keyOf($url)];
    $p = parse_url($url); parse_str($p['query'] ?? '', $q); $m = basename($p['path']);
    $json = fn(array $d, int $c = 200) => ['code' => $c, 'headers' => [], 'body' => json_encode($d)];
    if ($S['down'] === 'alles' || $S['down'] === $m) return ['code' => 500, 'headers' => [], 'body' => ''];
    if ($S['down'] === 'gesperrt') return $json(['error' => 'RepoTakendown'], 400);
    if ($m === 'com.atproto.sync.getLatestCommit') return $json(['rev' => $S['rev']]);
    if ($m === 'com.atproto.sync.getRepo') return ['code' => 200, 'headers' => [], 'body' => $S['car']];
    if ($m === 'com.atproto.sync.listBlobs') return $json(['cids' => array_keys($S['blobs'])]);
    return isset($S['blobs'][$q['cid']]) ? ['code' => 200, 'headers' => [], 'body' => $S['blobs'][$q['cid']]] : ['code' => 404, 'headers' => [], 'body' => ''];
};
/** Konto beim Server: $posts Beiträge, jeder dritte mit Bild; $off verschiebt, welche Bilder vorkommen */
$account = function (string $k, int $posts, int $off) use (&$W, $KEYS): void {
    $recs = []; $blobs = [];
    for ($i = 0; $i < $posts; $i++) {
        $extra = [];
        if ($i % 3 === 0) { $data = 'bild ' . $k . ($off + $i); $blobs[blobcid($data)] = $data; $extra = ['embed' => ['images' => [['image' => ref($data, 'image/png'), 'alt' => '']]]]; }
        $recs[sprintf('app.bsky.feed.post/3kaaaaaaa%04d', $i)] = post("Beitrag $i", $extra);
    }
    $W[$k]['seq']++;
    $W[$k]['rev'] = '3k' . str_pad(strtr(base_convert((string)$W[$k]['seq'], 10, 26), '0123456789abcdefghijklmnop', 'abcdefghijklmnopqrstuvwxyz'), 11, 'a', STR_PAD_LEFT);
    $W[$k]['car'] = mkcar($recs, $KEYS[$k], $W[$k]['rev']); $W[$k]['blobs'] = $blobs;
};
$rm = function (string $d) use (&$rm) { if (!is_dir($d)) return; foreach (array_diff(scandir($d), ['.', '..']) as $x) is_dir("$d/$x") ? $rm("$d/$x") : unlink("$d/$x"); rmdir($d); };

/** alles, was im gewählten Konto da ist: Stände (auch beiseitegelegte) und Bilder (auch .defekt) */
$snapshot = function (): array {
    clearstatcache();
    $d = skys_dir(); $stands = []; $blobs = [];
    foreach ((array)glob("$d/repo/*") as $f) if (preg_match('/^(\d{8}-\d{6})\.car(\.defekt)?$/D', basename($f), $m)) {
        $meta = skys_meta("$d/repo/$m[1].json" . ($m[2] ?? ''));
        $stands[$m[1]] = ['meta' => $meta, 'heil' => ($m[2] ?? '') === '' && $meta && hash_file('sha256', $f) === ($meta['sha256'] ?? '')];
    }
    ksort($stands, SORT_STRING);
    foreach ((array)glob("$d/blobs/b*") as $f) $blobs[preg_replace('/\.defekt$/D', '', basename($f))] = true;
    return [$stands, $blobs];
};
/** Konto (neu) einschalten; „Mein Konto“ liegt im Ordner selbst, die anderen darunter */
$enable = function (string $k) use ($ID, $KEYS): void {
    if ($ID[$k] !== '') { @mkdir(skys_base() . '/weitere', 0700); @mkdir(skys_base() . '/weitere/' . $ID[$k], 0700); }
    skys_with($ID[$k], fn() => skys_cfg_save(['an' => true, 'did' => $KEYS[$k], 'an_seit' => $GLOBALS['__skys_now'], 'bilder' => $k === 'mit', 'limit_gb' => 5] + skys_cfg()));
};

$runs = max(1, (int)(getenv('GN_SKY_ABLAEUFE') ?: ($argv[1] ?? 100))); $seed0 = (int)($argv[2] ?? 20270101);
$FEST = [20270267];   // Abläufe, die schon einmal einen Fehler gezeigt haben (589e2bd6) – laufen immer mit
$violations = []; $seen = ['kill' => 0, 'geloescht_stand' => 0, 'geloescht_blob' => 0, 'geschrumpft' => 0, 'defekt' => 0, 'voll' => 0, 'absicht' => 0, 'alles' => 0, 'stand_weitere' => 0, 'blob_weitere' => 0];
$fork = function_exists('pcntl_fork') && function_exists('posix_kill');
$seeds = array_merge($FEST, range($seed0, $seed0 + $runs - 1));
foreach ($seeds as $run => $seed) {
    if (count($violations) >= 5) break;
    mt_srand($seed);
    $dir = "$tmp/$run"; mkdir($dir, 0700); putenv("GN_SKY_SICHERUNG_DIR=$dir");
    $GLOBALS['__skys_now'] = gmmktime(14, 30, 0, 1, 10, 2027);
    $kill = -1; $log = [];
    $A = [];   // je Konto eigene Buchführung: Maßstab, „geschrumpft“ je Stand, seit wann ein Bild in keinem Stand mehr vorkommt, zuletzt gelesene Bilderlisten
    foreach ($KEYS as $k => $did) {
        $W[$k] = ['seq' => 100, 'down' => ''];
        $A[$k] = ['posts' => mt_rand(4, 12), 'off' => 0, 'ref' => null, 'shrunk' => [], 'unused' => [], 'memo' => []];
        $account($k, $A[$k]['posts'], 0); $enable($k);
    }
    for ($step = 0; $step < 60 && !$violations; $step++) {
        unset($GLOBALS['__skys_limit'], $GLOBALS['__skys_limit_extra']); $GLOBALS['__skys_free'] = 500 * 1073741824;
        $jump = [0, 1, 1, 1, 1, 2, 10, 35, 45, 100, 200, 400, -20][mt_rand(0, 12)];
        $GLOBALS['__skys_now'] += $jump ? $jump * 86400 + mt_rand(0, 3600) : 0;   // 0 = in derselben Sekunde
        $global = [];
        if (mt_rand(0, 14) === 0) { $GLOBALS['__skys_free'] = [SKYS_FREE_MIN, SKYS_FREE_MIN + SKYS_EXTRA_FREE][mt_rand(0, 1)]; $global[] = 'Platte knapp'; }
        $focus = array_keys($KEYS)[mt_rand(0, 2)];   // Störungen treffen meist ein Konto – die anderen dürfen davon nichts merken
        $before = []; $bBefore = [];
        foreach ($KEYS as $k => $did) {
            $a = &$A[$k]; $ev = $global; $W[$k]['down'] = '';
            $hit = $k === $focus || mt_rand(0, 4) === 0;
            skys_with($ID[$k], function () use ($k, &$a, &$ev, $hit, &$W, $account, $enable, &$seen, $snapshot, &$before, &$bBefore) {
                $dir = skys_dir();
                switch (mt_rand(0, 9)) {
                    case 0: $account($k, 0, $a['off']); $ev[] = 'geleert'; break;
                    case 1: $a['posts'] = max(1, intdiv($a['posts'], mt_rand(2, 4))); $account($k, $a['posts'], $a['off']); $ev[] = "geschrumpft auf {$a['posts']}"; break;
                    case 2: case 3: case 4: $a['posts'] = max(2, $a['posts'] + mt_rand(-1, 4)); $a['off'] += mt_rand(0, 3); $account($k, $a['posts'], $a['off']); $ev[] = "neu {$a['posts']}"; break;
                }
                if ($hit && mt_rand(0, 3) === 0) $ev[] = 'Server: ' . ($W[$k]['down'] = ['alles', 'gesperrt', 'com.atproto.sync.getRepo', 'com.atproto.sync.getLatestCommit', 'com.atproto.sync.listBlobs', 'com.atproto.sync.getBlob'][mt_rand(0, 5)]);
                if ($hit && mt_rand(0, 2) === 0) {
                    $files = array_values(array_filter(array_merge((array)glob("$dir/repo/*.car"), (array)glob("$dir/blobs/b*"), (array)glob("$dir/stand.json"), (array)glob("$dir/repo/*.json")), 'is_file'));
                    if ($files) {
                        // oft die neuesten Stände treffen – dort liegt die Gefahr
                        $cars = (array)glob("$dir/repo/*.car");
                        $f = $cars && mt_rand(0, 2) === 0 ? end($cars) : $files[mt_rand(0, count($files) - 1)];
                        $what = mt_rand(0, 2);
                        if ($what === 0) unlink($f); elseif ($what === 1) file_put_contents($f, ''); else { $c = (string)file_get_contents($f); if ($c !== '') {
                            // Bild und CAR: ein Bit kippt. JSON: unlesbar (ein gekipptes Bit IN gültigem JSON kann niemand erkennen – dafür gibt es keine Prüfsumme)
                            if (str_ends_with($f, '.json')) $c = substr($c, 1); else { $p = mt_rand(0, strlen($c) - 1); $c[$p] = chr(ord($c[$p]) ^ 1); }
                            file_put_contents($f, $c); } }
                        // selbst weggenommene Dateien zählen nicht als Löschung durch die Sicherung
                        $ev[] = ['entfernt', 'geleert', 'verfälscht'][$what] . ' ' . substr($f, strlen($dir) + 1);
                    }
                }
                if ($hit && mt_rand(0, 5) === 0) {
                    $room = mt_rand(0, 1) ? 100 : skys_used() + mt_rand(0, 2000);
                    $GLOBALS[$k === 'ich' ? '__skys_limit' : '__skys_limit_extra'] = $room; $ev[] = 'Grenze voll'; $seen['voll']++;
                }
                $confirm = false;
                if (mt_rand(0, 11) === 0 && skys_stand()['geschrumpft'] && ($nw = skys_newest())) { skys_cfg_save(['klein_stand' => $nw['zeit']] + skys_cfg()); $confirm = true; $ev[] = 'Das war Absicht'; $seen['absicht']++; }
                if ($hit && mt_rand(0, 40) === 0) { skys_delete(); $enable($k); $a['ref'] = null; $a['shrunk'] = []; $a['unused'] = []; $a['memo'] = []; $ev[] = 'Alles löschen'; $seen['alles']++; }
                [$before[$k], $bBefore[$k]] = $snapshot();
                // ist stand.json zerstört, ist der Maßstab nur noch so groß, wie er sich aus dem Vorhandenen ablesen lässt
                if (preg_grep('/ stand\.json$/', $ev)) {
                    $knows = ['n' => 0, 'bytes' => 0];
                    foreach ($before[$k] as $s) if ($s['meta']) $knows['n'] = max($knows['n'], $s['meta']['n']);
                    foreach ((array)glob("$dir/repo/*.car*") as $f) $knows['bytes'] = max($knows['bytes'], (int)filesize($f));
                    // ist der neueste vorhandene Stand demnach normal, ist wieder er der Maßstab; eine Bestätigung genau dieses Stands gilt weiter
                    if (($nw = skys_newest()) && (($nw['n'] * 2 >= $knows['n'] && $nw['bytes'] * 2 >= $knows['bytes']) || skys_cfg()['klein_stand'] === $nw['zeit'])) $knows = $nw;
                    $a['ref'] = $knows;
                }
                if ($confirm && ($top = skys_newest()) && !array_filter(array_keys(skys_defect_stands()), fn($z) => strcmp((string)$z, $top['zeit']) > 0)) $a['ref'] = $top;   // bestätigt wird der Stand, den die Karte zeigt
            });
            $log[] = "Schritt $step (+$jump T) [$k]: " . implode(', ', $ev);
            unset($a);
        }
        $killed = $fork && mt_rand(0, 5) === 0;
        if ($killed) {
            $kill = mt_rand(0, 12); $log[] = "Schritt $step: kill bei Abruf $kill";
            $pid = pcntl_fork();
            if ($pid === 0) { skys_run(true); posix_kill(posix_getpid(), 9); }
            pcntl_waitpid($pid, $status); $seen['kill']++; $kill = -1;
        } else $log[] = "Schritt $step → " . skys_run(true);

        foreach ($KEYS as $k => $DID) {
            $a = &$A[$k];
            skys_with($ID[$k], function () use ($k, &$a, $DID, $run, &$violations, &$seen, $log, $before, $bBefore, $snapshot) {
                [$after, $bAfter] = $snapshot();
                // neue Stände in die Buchführung
                foreach ($after as $z => $s) if (!isset($before[$k][$z]) && ($m = $s['meta'])) {
                    if ($a['ref'] && ($m['n'] * 2 < $a['ref']['n'] || $m['bytes'] * 2 < $a['ref']['bytes'])) { $a['shrunk'][$z] = true; $seen['geschrumpft']++; } else { $a['ref'] = $m; unset($a['shrunk'][$z]); }
                }
                if (count(skys_defect_stands())) $seen['defekt']++;
                $now = skys_now(); $ref = $a['ref']; $shrunk = $a['shrunk'];
                // gibt es einen unversehrten, nicht geschrumpften neueren Stand desselben Kontos?
                $newerGood = function (string $z) use ($after, $shrunk, $ref, $DID): bool {
                    foreach ($after as $y => $s) {
                        if (strcmp((string)$y, $z) <= 0 || !$s['heil'] || $s['meta']['did'] !== $DID) continue;
                        // „Das war Absicht“ hebt die Markierung auf: dann zählt der Vergleich mit dem bestätigten Maßstab
                        if (!isset($shrunk[$y]) || ($ref && $s['meta']['n'] * 2 >= $ref['n'] && $s['meta']['bytes'] * 2 >= $ref['bytes'])) return true;
                    }
                    return false;
                };
                $oldestMonth = gmdate('Ym', strtotime(gmdate('Y-m-01', $now) . ' UTC -11 months'));
                foreach (array_keys(array_diff_key($before[$k], $after)) as $z) {
                    $z = (string)$z; $seen['geloescht_stand']++; if ($k !== 'ich') $seen['stand_weitere']++;
                    $age = $now - DateTimeImmutable::createFromFormat('Ymd-His', $z, new DateTimeZone('UTC'))->getTimestamp();
                    $month = substr($z, 0, 6); $later = false;
                    foreach (array_keys($before[$k] + $after) as $y) if (strcmp((string)$y, $z) > 0 && substr((string)$y, 0, 6) === $month) $later = true;
                    if (!$newerGood($z)) $violations[] = [$run, "[$k] Stand $z gelöscht ohne neueren guten Stand", $log];
                    elseif ($age <= 30 * 86400 || ($month >= $oldestMonth && !$later)) $violations[] = [$run, "[$k] Stand $z vor Ablauf der Frist gelöscht", $log];
                }
                // Bilder: seit wann nennt sie kein Stand mehr?
                $named = [];
                foreach ($after as $z => $s) {   // nur vorhandene Stände zählen – auch wenn ihr Beiwerk gerade unlesbar ist, nennen sie ihre Bilder weiter
                    if ($s['meta']) $a['memo'][$z] = $s['meta']['blobs'];
                    foreach ($s['meta']['blobs'] ?? $a['memo'][$z] ?? [] as $c) $named[$c] = true;
                }
                foreach (array_keys($bAfter + $bBefore[$k]) as $c) if (isset($named[$c])) unset($a['unused'][$c]); else $a['unused'][$c] = min($a['unused'][$c] ?? $now, $now);   // wird die Uhr zurückgestellt, zählt die frühere Zeit
                foreach (array_keys(array_diff_key($bBefore[$k], $bAfter)) as $c) {
                    $seen['geloescht_blob']++; if ($k !== 'ich') $seen['blob_weitere']++;
                    if (isset($named[$c])) $violations[] = [$run, "[$k] Bild gelöscht, obwohl ein Stand es nennt", $log];
                    elseif (!$newerGood('0')) $violations[] = [$run, "[$k] Bild gelöscht ohne guten Stand", $log];
                    elseif ($now - ($a['unused'][$c] ?? $now) < SKYS_BLOB_GRACE) $violations[] = [$run, "[$k] Bild vor Ablauf der 90 Tage gelöscht", $log];
                    unset($a['unused'][$c]);
                }
                if ($k === 'ohne' && $bAfter) $violations[] = [$run, '[ohne] Bild geladen, obwohl Bilder aus sind', $log];
            });
            unset($a);
        }
    }
    $rm($dir);
}
$rm($tmp);
foreach (array_slice($violations, 0, 3) as [$r, $what, $log]) echo "Verstoß in Ablauf $r (Startwert " . $seeds[$r] . "): $what\n  " . implode("\n  ", array_slice($log, -12)) . "\n";
t(!$violations, "Grundregel in $runs zufälligen Abläufen (dazu " . count($FEST) . " feste) eingehalten");
t($runs < 50 || $fork && $seen['kill'] > 20 && $seen['geloescht_stand'] > 20 && $seen['geloescht_blob'] > 5 && $seen['geschrumpft'] > 20 && $seen['defekt'] > 20 && $seen['voll'] > 20 && $seen['absicht'] > 3 && $seen['alles'] > 3 && $seen['stand_weitere'] > 20 && $seen['blob_weitere'] > 3,
    'die Abläufe haben alles wirklich durchgespielt (' . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($seen), $seen)) . ')');
echo "\n" . ($n - $fails) . " von $n ok\n";
exit($fails ? 1 : 0);
