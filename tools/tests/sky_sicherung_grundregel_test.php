<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Grundregel der Bluesky-Sicherung über viele zufällige Abläufe (fester Zufallswert):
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

$DID = 'did:plc:' . str_repeat('a', 24);
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = fn(string $m, string $url) => ['code' => 200, 'headers' => [], 'body' => json_encode(['id' => $DID, 'alsoKnownAs' => [], 'service' => [['id' => '#atproto_pds', 'type' => 'AtprotoPersonalDataServer', 'serviceEndpoint' => 'https://pds.example.org']]])];
$GLOBALS['__skys_sleep'] = function (float $s) {};
$W = [];
$GLOBALS['__sky_http'] = function (string $url) use (&$W) {
    if ($W['kill'] >= 0 && $W['kill']-- === 0) posix_kill(posix_getpid(), 9);
    $p = parse_url($url); parse_str($p['query'] ?? '', $q); $m = basename($p['path']);
    $json = fn(array $d, int $c = 200) => ['code' => $c, 'headers' => [], 'body' => json_encode($d)];
    if ($W['down'] === 'alles' || $W['down'] === $m) return ['code' => 500, 'headers' => [], 'body' => ''];
    if ($W['down'] === 'gesperrt') return $json(['error' => 'RepoTakendown'], 400);
    if ($m === 'com.atproto.sync.getLatestCommit') return $json(['rev' => $W['rev']]);
    if ($m === 'com.atproto.sync.getRepo') return ['code' => 200, 'headers' => [], 'body' => $W['car']];
    if ($m === 'com.atproto.sync.listBlobs') return $json(['cids' => array_keys($W['blobs'])]);
    return isset($W['blobs'][$q['cid']]) ? ['code' => 200, 'headers' => [], 'body' => $W['blobs'][$q['cid']]] : ['code' => 404, 'headers' => [], 'body' => ''];
};
/** Konto beim Server: $posts Beiträge, jeder dritte mit Bild; $off verschiebt, welche Bilder vorkommen */
$account = function (int $posts, int $off) use (&$W, $DID): void {
    $recs = []; $blobs = [];
    for ($i = 0; $i < $posts; $i++) {
        $extra = [];
        if ($i % 3 === 0) { $data = 'bild ' . ($off + $i); $blobs[blobcid($data)] = $data; $extra = ['embed' => ['images' => [['image' => ref($data, 'image/png'), 'alt' => '']]]]; }
        $recs[sprintf('app.bsky.feed.post/3kaaaaaaa%04d', $i)] = post("Beitrag $i", $extra);
    }
    $W['seq']++;
    $W['rev'] = '3k' . str_pad(strtr(base_convert((string)$W['seq'], 10, 26), '0123456789abcdefghijklmnop', 'abcdefghijklmnopqrstuvwxyz'), 11, 'a', STR_PAD_LEFT);
    $W['car'] = mkcar($recs, $DID, $W['rev']); $W['blobs'] = $blobs; $W['posts'] = $posts;
};
$rm = function (string $d) use (&$rm) { if (!is_dir($d)) return; foreach (array_diff(scandir($d), ['.', '..']) as $x) is_dir("$d/$x") ? $rm("$d/$x") : unlink("$d/$x"); rmdir($d); };

/** alles, was da ist: Stände (auch beiseitegelegte) und Bilder (auch .defekt) */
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

$runs = max(1, (int)(getenv('GN_SKY_ABLAEUFE') ?: ($argv[1] ?? 100))); $seed0 = (int)($argv[2] ?? 20270101);
$violations = []; $seen = ['kill' => 0, 'geloescht_stand' => 0, 'geloescht_blob' => 0, 'geschrumpft' => 0, 'defekt' => 0, 'voll' => 0, 'absicht' => 0, 'alles' => 0];
$fork = function_exists('pcntl_fork') && function_exists('posix_kill');
for ($run = 0; $run < $runs && count($violations) < 5; $run++) {
    mt_srand($seed0 + $run);
    $dir = "$tmp/$run"; mkdir($dir, 0700); putenv("GN_SKY_SICHERUNG_DIR=$dir");
    $now = gmmktime(14, 30, 0, 1, 10, 2027);
    $GLOBALS['__skys_now'] = $now;
    $W = ['seq' => 100, 'kill' => -1, 'down' => ''];
    $posts = mt_rand(4, 14); $off = 0; $account($posts, $off);
    $enable = fn() => skys_cfg_save(['an' => true, 'did' => $DID, 'an_seit' => $GLOBALS['__skys_now']] + skys_cfg());
    $enable();
    // eigene Buchführung: Maßstab, „geschrumpft“ je Stand, seit wann ein Bild in keinem Stand mehr vorkommt
    $ref = null; $shrunk = []; $unused = []; $log = []; $memo = [];   // je Stand die zuletzt gelesene Bilderliste
    for ($step = 0; $step < 60; $step++) {
        $GLOBALS['__skys_limit'] = null; unset($GLOBALS['__skys_limit']); $GLOBALS['__skys_free'] = 500 * 1073741824;
        $W['kill'] = -1; $W['down'] = '';
        $jump = [0, 1, 1, 1, 1, 2, 10, 35, 45, 100, 200, 400, -20][mt_rand(0, 12)];
        $GLOBALS['__skys_now'] += $jump ? $jump * 86400 + mt_rand(0, 3600) : 0;   // 0 = in derselben Sekunde
        $ev = [];
        // Konto
        switch (mt_rand(0, 9)) {
            case 0: $account(0, $off); $ev[] = 'geleert'; break;
            case 1: $posts = max(1, intdiv($posts, mt_rand(2, 4))); $account($posts, $off); $ev[] = "geschrumpft auf $posts"; break;
            case 2: case 3: case 4: $posts = max(2, $posts + mt_rand(-1, 4)); $off += mt_rand(0, 3); $account($posts, $off); $ev[] = "neu $posts"; break;
        }
        // Störungen
        if (mt_rand(0, 5) === 0) $ev[] = 'Server: ' . ($W['down'] = ['alles', 'gesperrt', 'com.atproto.sync.getRepo', 'com.atproto.sync.getLatestCommit', 'com.atproto.sync.listBlobs', 'com.atproto.sync.getBlob'][mt_rand(0, 5)]);
        if (mt_rand(0, 4) === 0) {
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
        if (mt_rand(0, 9) === 0) { $GLOBALS['__skys_limit'] = mt_rand(0, 1) ? 100 : skys_used() + mt_rand(0, 2000); $ev[] = 'Grenze voll'; $seen['voll']++; }
        if (mt_rand(0, 14) === 0) { $GLOBALS['__skys_free'] = SKYS_FREE_MIN; $ev[] = 'Platte voll'; }
        $confirm = false;
        if (mt_rand(0, 11) === 0 && skys_stand()['geschrumpft'] && ($nw = skys_newest())) { skys_cfg_save(['klein_stand' => $nw['zeit']] + skys_cfg()); $confirm = true; $ev[] = 'Das war Absicht'; $seen['absicht']++; }
        if (mt_rand(0, 60) === 0) { skys_delete(); $enable(); $ref = null; $shrunk = []; $unused = []; $memo = []; $ev[] = 'Alles löschen'; $seen['alles']++; }

        [$before, $bBefore] = $snapshot();
        // ist stand.json zerstört, ist der Maßstab nur noch so groß, wie er sich aus dem Vorhandenen ablesen lässt
        if (preg_grep('/ stand\.json$/', $ev)) {
            $knows = ['n' => 0, 'bytes' => 0];
            foreach ($before as $s) if ($s['meta']) $knows['n'] = max($knows['n'], $s['meta']['n']);
            foreach ((array)glob("$dir/repo/*.car*") as $f) $knows['bytes'] = max($knows['bytes'], (int)filesize($f));
            // ist der neueste vorhandene Stand demnach normal, ist wieder er der Maßstab
            if (($nw = skys_newest()) && (($nw['n'] * 2 >= $knows['n'] && $nw['bytes'] * 2 >= $knows['bytes']) || skys_cfg()['klein_stand'] === $nw['zeit'])) $knows = $nw;   // eine Bestätigung genau dieses Stands gilt weiter
            $ref = $knows;
        }
        if ($confirm && ($top = skys_newest()) && !array_filter(array_keys(skys_defect_stands()), fn($z) => strcmp((string)$z, $top['zeit']) > 0)) $ref = $top;   // bestätigt wird der Stand, den die Karte zeigt
        $kill = $fork && mt_rand(0, 5) === 0;
        if ($kill) {
            $W['kill'] = mt_rand(0, 6); $ev[] = 'kill bei Abruf ' . $W['kill'];
            $pid = pcntl_fork();
            if ($pid === 0) { skys_run(true); posix_kill(posix_getpid(), 9); }
            pcntl_waitpid($pid, $status); $seen['kill']++;
            $line = '(abgebrochen)';
        } else $line = skys_run(true);
        $log[] = "Schritt $step (+$jump T): " . implode(', ', $ev) . " → $line";
        [$after, $bAfter] = $snapshot();

        // neue Stände in die Buchführung
        foreach ($after as $z => $s) if (!isset($before[$z]) && ($m = $s['meta'])) {
            if ($ref && ($m['n'] * 2 < $ref['n'] || $m['bytes'] * 2 < $ref['bytes'])) { $shrunk[$z] = true; $seen['geschrumpft']++; } else { $ref = $m; unset($shrunk[$z]); }
        }
        $defect = count(skys_defect_stands()); if ($defect) $seen['defekt']++;
        $now = skys_now();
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
        foreach (array_keys(array_diff_key($before, $after)) as $z) {
            $z = (string)$z; $seen['geloescht_stand']++;
            $age = $now - DateTimeImmutable::createFromFormat('Ymd-His', $z, new DateTimeZone('UTC'))->getTimestamp();
            $month = substr($z, 0, 6); $later = false;
            foreach (array_keys($before + $after) as $y) if (strcmp((string)$y, $z) > 0 && substr((string)$y, 0, 6) === $month) $later = true;
            if (!$newerGood($z)) $violations[] = [$run, "Stand $z gelöscht ohne neueren guten Stand", $log];
            elseif ($age <= 30 * 86400 || ($month >= $oldestMonth && !$later)) $violations[] = [$run, "Stand $z vor Ablauf der Frist gelöscht", $log];
        }
        // Bilder: seit wann nennt sie kein Stand mehr?
        $named = [];
        foreach ($after as $z => $s) {   // nur vorhandene Stände zählen – auch wenn ihr Beiwerk gerade unlesbar ist, nennen sie ihre Bilder weiter
            if ($s['meta']) $memo[$z] = $s['meta']['blobs'];
            foreach ($s['meta']['blobs'] ?? $memo[$z] ?? [] as $c) $named[$c] = true;
        }
        foreach (array_keys($bAfter + $bBefore) as $c) if (isset($named[$c])) unset($unused[$c]); else $unused[$c] = min($unused[$c] ?? $now, $now);   // wird die Uhr zurückgestellt, zählt die frühere Zeit
        foreach (array_keys(array_diff_key($bBefore, $bAfter)) as $c) {
            $seen['geloescht_blob']++;
            $good = $newerGood('0');
            if (isset($named[$c])) $violations[] = [$run, "Bild gelöscht, obwohl ein Stand es nennt", $log];
            elseif (!$good) $violations[] = [$run, "Bild gelöscht ohne guten Stand", $log];
            elseif ($now - ($unused[$c] ?? $now) < SKYS_BLOB_GRACE) $violations[] = [$run, "Bild vor Ablauf der 90 Tage gelöscht", $log];
            unset($unused[$c]);
        }
        if ($violations) break;
    }
    $rm($dir);
}
$rm($tmp);
foreach (array_slice($violations, 0, 3) as [$r, $what, $log]) echo "Verstoß in Ablauf $r (Startwert " . ($seed0 + $r) . "): $what\n  " . implode("\n  ", array_slice($log, -12)) . "\n";
t(!$violations, "Grundregel in $runs zufälligen Abläufen eingehalten");
t($runs < 50 || $fork && $seen['kill'] > 20 && $seen['geloescht_stand'] > 20 && $seen['geloescht_blob'] > 5 && $seen['geschrumpft'] > 20 && $seen['defekt'] > 20 && $seen['voll'] > 20 && $seen['absicht'] > 3 && $seen['alles'] > 3,
    'die Abläufe haben alles wirklich durchgespielt (' . implode(', ', array_map(fn($k, $v) => "$k $v", array_keys($seen), $seen)) . ')');
echo "\n" . ($n - $fails) . " von $n ok\n";
exit($fails ? 1 : 0);
