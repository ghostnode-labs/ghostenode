<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky, Sende-Ablauf als Zufallstest: viele Abläufe mit Abbruch und Fehler an jeder Stelle, abgelaufenem Token, zweitem Fenster,
 * Doppelklick, Entwurf laden und Aufräumen. Die Fenster verhalten sich wie inc/data/ghostsky/schreiben.js. Fester Startwert.
 * Nie ein Beitrag doppelt, nie ein anderer Text als der zuletzt bestätigte, nie „Gesendet“ ohne dass genau dieser Text online ist.
 * Mit Bildern und Alt-Texten (auch überlangen); ein Entwurf behält weder Bilder noch Alt-Texte. „Fortsetzen“ verliert nie Bilder.
 * Nur Attrappen.   php tools/tests/ghostsky_senden_zufall_test.php [Startwert] [Abläufe] [alle = nach dem ersten Fehler weiter zählen]
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$root = realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/gnskyz-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers'); touch(SV_SUPERUSERS_FILE);
ini_set('log_errors', '1'); ini_set('error_log', $tmp . '/php.log');
putenv('GN_SKY_PUBLIC=' . $tmp . '/sky.public');
$_SERVER['REMOTE_ADDR'] = '203.0.113.78'; $_SERVER['HTTP_HOST'] = 'site-test.de';
require_once $root . '/inc/core/pages.php';
require_once $root . '/inc/modules/ghostsky_write.php';
require_once $root . '/inc/modules/konto_loeschen.php';
require_once $root . '/inc/modules/me.php';
$GLOBALS['FAKE_FILE'] = $tmp . '/fake.json';
require __DIR__ . '/lib/atpc_fake.php';
test_2fa_boot($tmp);
$GLOBALS['__gsw_files'] = true;

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n"; if (!$ok) $fails++; }
$unrate = function () { foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) @unlink($f); };
set_setting('site_url', 'https://site-test.de');
$db = site_db();
$OWN = auth_owner_id() ?: auth_create('gswz' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
test_2fa_login($OWN); $me = current_user(true);
$GLOBALS['FAKE'] = [];
atpc_start($OWN, AF_HANDLE, 's', true);
$id = atpc_finish($OWN, ['state' => af_state()['par']['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'], 's')['id'];

$seed = (int)($argv[1] ?? 20270102);
$runs = (int)($argv[2] ?? 500);
mt_srand($seed);
$pick = fn(array $a) => $a[mt_rand(0, count($a) - 1)];
$plc = ATP_PLC . '/' . AF_DID;
$clock = 0;                 // vorgestellte Uhr (Token laufen ab, Aufräumen)
$windows = []; $lineage = 0; $version = 0; $log = []; $broken = []; $count = [];
// Bilder: die Breite ist die Kennung (das Neu-Kodieren behält sie)
$picture = 20;   // global (auch für „neu ausgewählt“)
$png = [];
$files = function (array $bilder) use (&$png, $tmp): array {
    $o = [];
    foreach ($bilder as $i => $list) {
        if (!$list) continue;
        $f = ['name' => [], 'tmp_name' => [], 'error' => []];
        foreach ($list as $breite) {
            if (!isset($png[$breite])) { $im = imagecreatetruecolor($breite, 12); imagefill($im, 0, 0, imagecolorallocate($im, 30, 90, 160)); ob_start(); imagepng($im); $png[$breite] = (string)ob_get_clean(); }
            $path = "$tmp/bild-$breite.png"; if (!is_file($path)) file_put_contents($path, $png[$breite]);
            $f['name'][] = 'x.png'; $f['tmp_name'][] = $path; $f['error'][] = UPLOAD_ERR_OK;
        }
        $o['img' . $i] = $f;
    }
    return $o;
};
$newPictures = function () use (&$picture): array { $o = []; for ($k = mt_rand(0, 3) > 1 ? mt_rand(1, 2) : 0; $k > 0; $k--) $o[] = ++$picture; return $o; };
$newAlt = function () use (&$version): string { $r = mt_rand(0, 5); return 'Alt ' . (++$version) . ($r === 0 ? str_repeat(' lang', 90) : ($r === 1 ? str_repeat(' sehr lang', 150) : '')); };   // 300–1000 und darüber
/** Bild-Breiten je online stehendem Beitrag (Schlüssel: Text) */
$online = function (): array {
    $o = [];
    foreach (af_state()['records'] ?? [] as $k => $r) if (str_starts_with($k, 'app.bsky.feed.post/')) $o[(string)$r['text']] = array_map(fn($x) => (int)$x['aspectRatio']['width'], $r['embed']['images'] ?? []);
    return $o;
};
$promised = [];   // je Herkunft: Bilder des zuletzt frei abgeschickten Stands – die darf „Fortsetzen“ nie verlieren
$posts = function (): array { $o = []; foreach (af_state()['records'] ?? [] as $k => $r) if (str_starts_with($k, 'app.bsky.feed.post/')) $o[$k] = (string)$r['text']; return $o; };
$text = function (int $line, int $i) use (&$version): string { return 'L' . $line . '-p' . $i . '-v' . (++$version); };
$api = function (string $act, array $in, array $f = []) use (&$me, $id, $unrate) { $unrate(); atpc_cache_drop($id); return gsw_write_api($me, $act, $in + ['konto' => $id], $f); };
$newWindow = function () use (&$lineage, $text, $newPictures, $newAlt): array {
    $line = ++$lineage; $parts = []; $bilder = []; $alts = [];
    for ($i = 0, $k = mt_rand(1, 3); $i < $k; $i++) { $parts[] = $text($line, $i); $bilder[$i] = $newPictures(); $alts[$i] = array_map(fn($x) => $newAlt(), $bilder[$i]); }
    return ['line' => $line, 'parts' => $parts, 'bilder' => $bilder, 'alts' => $alts, 'shown' => null, 'braucht' => null, 'einmal' => bin2hex(random_bytes(16)), 'frozen' => false, 'draft' => 0, 'stand' => '', 'open' => true,
        'gate' => mt_rand(0, 3) ? 'all' : 'none', 'quotes' => mt_rand(0, 3) ? '1' : '0'];
};
$save = function (array &$w) use ($api): void {
    $d = ['parts' => array_map(fn($x) => ['text' => $x, 'card' => '', 'media' => []], $w['parts']), 'einmal' => $w['einmal'], 'gate' => $w['gate'], 'quotes' => $w['quotes'], 'labels' => '', 'lang' => 'de'];
    $j = $api('draft_save', ['id' => $w['draft'], 'data' => json_encode($d)]);
    if (!empty($j['ok'])) $w['draft'] = $j['id'];
};
/** wie submit() in schreiben.js; $net: 'ok' | 'weg' (Antwort kommt nicht an) | 'gesperrt' (Seite antwortet ohne Felder) */
$send = function (int $wi, string $net = 'ok') use (&$windows, &$log, &$broken, &$count, &$promised, $save, $api, $posts, $files, $online): void {
    $w = $windows[$wi];
    if (!$w['open']) return;
    $save($w); $windows[$wi]['draft'] = $w['draft'];
    // „Fortsetzen“ verspricht die Bilder des gespeicherten Stands – auch über spätere Fehler hinweg, bis „Gesendet“
    if ($w['frozen']) { $w['braucht'] = $w['shown'] ?? array_map('count', $promised[$w['line']] ?? []); $windows[$wi]['braucht'] = $w['braucht']; }
    $parts = [];
    foreach ($w['parts'] as $i => $x) $parts[] = ['text' => $x, 'alts' => $w['alts'][$i] ?? []];
    $in = ['einmal' => $w['einmal'], 'draft' => $w['draft'], 'stand' => $w['stand'], 'weiter' => $w['frozen'] ? '1' : '', 'parts' => json_encode($parts),
        'gate' => $w['gate'], 'quotes' => $w['quotes'], 'labels' => '', 'lang' => 'de', 'reply' => '', 'quote' => ''];
    $before = $posts();
    $j = $net === 'gesperrt' ? ['ok' => false] : $api('publish', $in, $files($w['bilder']));
    // 2. nie ein anderer Text als der bestätigte
    foreach (array_diff_key($posts(), $before) as $x) {
        $ok = in_array($x, $w['parts'], true);
        foreach ($windows as $o) $ok = $ok || in_array($x, $o['sending'] ?? [], true);   // verschachtelter zweiter Klick
        if (!$ok) $broken[] = 'anderer Text gesendet: ' . $x . ' statt ' . implode(',', $w['parts']);
    }
    // versprochen ist, was der Server von einem freien Absenden wirklich als Stand angenommen hat (nicht: gesperrt, besetzt, abweichend)
    if (!$w['frozen'] && empty($j['stand']) && (!empty($j['ok']) || (!empty($j['resume']) && ($j['why'] ?? '') !== 'busy'))) $promised[$w['line']] = $w['bilder'];
    if ($net === 'weg') $j = ['ok' => false, 'resume' => true];
    $log[] = 'F' . $wi . ' sendet ' . implode(',', $w['parts']) . ' → ' . ($j['ok'] ?? false ? 'Gesendet' : ($j['error'] ?? 'nichts') . ' resume=' . var_export($j['resume'] ?? null, true));
    if (!empty($j['ok'])) {
        $count['ok'] = ($count['ok'] ?? 0) + 1;
        $there = $online();
        foreach ($w['parts'] as $i => $x) {
            if (!in_array($x, $posts(), true)) { $broken[] = '„Gesendet“, aber nicht online: ' . $x; continue; }
            // was das Fenster zeigt: die eigenen Bilder bzw. die vom Server genannte Zahl des gespeicherten Stands
            if ($w['shown'] !== null ? count($there[$x]) !== $w['shown'][$i] : $there[$x] !== ($w['bilder'][$i] ?? [])) $broken[] = 'andere Bilder online als angezeigt: ' . $x;
            if (count($there[$x]) < ($w['braucht'][$i] ?? 0)) $broken[] = 'Bild verloren beim Fortsetzen: ' . $x;
        }
        $windows[$wi]['open'] = false;
        return;
    }
    if (!empty($j['stand'])) {
        $windows[$wi]['stand'] = $j['stand']; $windows[$wi]['parts'] = $j['texte']; $count['anders'] = ($count['anders'] ?? 0) + 1;
        if (isset($j['anhang'])) { $windows[$wi]['shown'] = array_column($j['anhang'], 'bilder'); $windows[$wi]['bilder'] = []; $windows[$wi]['alts'] = []; }
    }
    if (!isset($j['resume'])) return;
    $windows[$wi]['frozen'] = $j['resume'];
    if (!$j['resume']) {
        // nur wenn der Server den Stand ablehnt (und das sagt), wählt sie die Bilder neu aus
        if (!empty($j['zusatz'])) { foreach ($w['braucht'] ?? [] as $i => $k) for ($windows[$wi]['bilder'][$i] = [], $windows[$wi]['alts'][$i] = []; $k > 0; $k--) { $windows[$wi]['bilder'][$i][] = ++$GLOBALS['picture']; $windows[$wi]['alts'][$i][] = 'neu'; } $count['abgelehnt_neu'] = ($count['abgelehnt_neu'] ?? 0) + 1; }
        if (($j['why'] ?? '') === 'denied') $windows[$wi]['braucht'] = null;
        $windows[$wi]['shown'] = null; $windows[$wi]['stand'] = '';
    }
    if ($j['resume']) $save($windows[$wi]);
};
$check = function () use (&$broken, $posts): void {
    // 1. nie doppelt: je Fenster-Herkunft und Teil höchstens ein Beitrag
    $seen = [];
    foreach ($posts() as $x) { $k = preg_replace('/-v\d+$/', '', $x); if (isset($seen[$k])) $broken[] = 'doppelt: ' . $seen[$k] . ' und ' . $x; $seen[$k] = $x; }
};
$wipe = function () { $s = af_state(); unset($s['records'], $s['writes'], $s['creates'], $s['blobs']); af_state($s); };

$faults = ['keiner', 'keiner', 'keiner', 'fehler', 'verloren', 'nicht_angekommen', 'absturz', 'tot', 'token', 'token_plc', 'plc_mitte', 'nachsehen_weg', 'antwort_weg', 'bremse', 'abgelehnt', 'verzeichnis_weg_spaeter', 'gesperrt', 'doppelklick', 'zweites_fenster', 'sperre_alt', 'anmeldung_weg'];
$start = microtime(true);
$alle = ($argv[3] ?? '') === 'alle'; $found = [];
for ($run = 0; $run < $runs && ($alle || !$broken); $run++) {
    if ($alle && $broken) { foreach ($broken as $b) { $k = explode(':', $b)[0]; $found[$k] = ($found[$k] ?? 0) + 1; } $broken = []; }
    $db->exec('DELETE FROM atpc_pub'); $db->exec('DELETE FROM atpc_draft'); $db->exec('UPDATE atpc_session SET pause_until = 0');
    set_setting('gsw_day_' . $OWN, '');
    $wipe(); $log = []; $promised = [];
    $windows = [$newWindow()];
    // jeder fünfte Ablauf beginnt gezielt: Bild-Beitrag bleibt stecken → aus dem Entwurf fortsetzen → zweimal vorübergehende Störung möglich
    $script = [];
    if (mt_rand(0, 4) === 0) {
        if (!$windows[0]['bilder'][0]) { $windows[0]['bilder'][0] = [++$picture]; $windows[0]['alts'][0] = ['Alt']; }
        $later = fn() => ['senden', $pick(['bremse', 'verzeichnis_weg_spaeter', 'keiner'])];
        $script = [['senden', 'nicht_angekommen'], ['neu_laden', ''], $later(), $later(), ['senden', 'keiner']];
    }
    for ($step = 0, $steps = mt_rand(3, 9); ($step < $steps || $script) && !$broken; $step++) {
        $GLOBALS['FAKE'] = []; unset($GLOBALS['__af_hook']);
        $open = array_keys(array_filter($windows, fn($w) => $w['open']));
        $todo = $open ? $pick(['senden', 'senden', 'senden', 'senden', 'aendern', 'alt', 'bild', 'sichern', 'laden', 'laden', 'aufraeumen', 'teil_weg', 'neues_fenster', 'neu_laden', 'neu_laden']) : $pick(['laden', 'neues_fenster', 'aufraeumen']);
        $wi = $open ? $pick($open) : 0;
        $gezielt = $script && $open ? array_shift($script) : null;
        if ($gezielt) { $todo = $gezielt[0]; $wi = (int)max($open); } else $script = [];
        if ($todo === 'neues_fenster') { if (count($windows) < 4) $windows[] = $newWindow(); continue; }
        if ($todo === 'aendern') { if (!$windows[$wi]['frozen']) { $i = mt_rand(0, count($windows[$wi]['parts']) - 1); $windows[$wi]['parts'][$i] = $text($windows[$wi]['line'], $i); $log[] = 'F' . $wi . ' ändert Teil ' . $i; } continue; }
        if ($todo === 'teil_weg') { if (!$windows[$wi]['frozen'] && count($windows[$wi]['parts']) > 1) { array_pop($windows[$wi]['parts']); $windows[$wi]['braucht'] = null; $n2 = count($windows[$wi]['parts']); unset($windows[$wi]['bilder'][$n2], $windows[$wi]['alts'][$n2]); } continue; }
        // Alt-Texte ändert auch ein festgehaltenes Fenster (der Server darf sich nicht darauf verlassen, dass sie fest sind)
        if ($todo === 'alt') { $i = mt_rand(0, count($windows[$wi]['parts']) - 1); if (!empty($windows[$wi]['bilder'][$i])) { $windows[$wi]['alts'][$i][0] = $newAlt(); $log[] = 'F' . $wi . ' ändert Alt-Text ' . $i; } continue; }
        if ($todo === 'bild') { if (!$windows[$wi]['frozen']) { $i = mt_rand(0, count($windows[$wi]['parts']) - 1); $windows[$wi]['braucht'] = null; $windows[$wi]['bilder'][$i] = $newPictures(); $windows[$wi]['alts'][$i] = array_map(fn($x) => $newAlt(), $windows[$wi]['bilder'][$i]); $log[] = 'F' . $wi . ' andere Bilder ' . $i; } continue; }
        if ($todo === 'sichern') { $save($windows[$wi]); continue; }
        if ($todo === 'aufraeumen') { $clock += 200000; $GLOBALS['__atpc_now'] = time() + $clock; atpc_purge(); $log[] = 'Aufräumen'; continue; }
        // „neu laden“: das festgehaltene Fenster schließen und aus seinem Entwurf fortsetzen
        $reload = $todo === 'neu_laden' && $windows[$wi]['frozen'] && $windows[$wi]['draft'] > 0 ? $windows[$wi]['draft'] : 0;
        if ($todo === 'neu_laden' && !$reload) continue;
        if ($todo === 'laden' || $reload) {
            if ($reload) $windows[$wi]['open'] = false;
            $rows = gsw_draft_rows($OWN);
            if (!$rows || count($windows) >= 8) continue;
            $j = $api('draft_load', ['id' => $reload ?: $pick($rows)['id']]);
            if (empty($j['ok'])) continue;
            $p = array_column($j['data']['parts'], 'text');
            if (!preg_match('/^L(\d+)-/', $p[0], $m)) continue;
            $w = ['line' => (int)$m[1], 'parts' => $p, 'bilder' => [], 'alts' => [], 'shown' => null, 'braucht' => null, 'einmal' => $j['data']['einmal'] ?: bin2hex(random_bytes(16)), 'frozen' => !empty($j['stand']), 'draft' => $j['id'], 'stand' => '', 'open' => true, 'gate' => $j['data']['gate'], 'quotes' => $j['data']['quotes']];
            // „Sende-Stand abgelaufen, bitte prüfen“: sie sieht nach und schreibt, was noch fehlt, neu
            if (!empty($j['hinweis'])) { $w['line'] = ++$lineage; foreach ($w['parts'] as $i => $x) $w['parts'][$i] = $text($w['line'], $i); $count['abgelaufen'] = ($count['abgelaufen'] ?? 0) + 1; }
            $windows[] = $w; $log[] = 'Entwurf geladen → F' . (count($windows) - 1);
            continue;
        }
        // senden
        // festgehaltene Fenster öfter mit vorübergehenden Fehlern, freie öfter mit „erster Beitrag kam nicht an“
        $fault = $gezielt ? $gezielt[1] : (mt_rand(0, 1) ? $pick($faults) : ($windows[$wi]['frozen'] ? $pick(['bremse', 'verzeichnis_weg_spaeter', 'keiner']) : $pick(['nicht_angekommen', 'antwort_weg', 'keiner'])));
        $count[$fault] = ($count[$fault] ?? 0) + 1;
        $log[] = 'F' . $wi . ': ' . $fault;
        $at = (int)(af_state()['creates'] ?? 0) + ($fault === 'nicht_angekommen' && ($gezielt || mt_rand(0, 1)) ? 1 : mt_rand(1, 4));   // an welcher Stelle (Beitrag, Regel, Sperre)
        $net = 'ok'; $hit = 0;
        $expire = function () use (&$clock) { $clock += 1000; $GLOBALS['__atpc_now'] = time() + $clock; };
        $other = count($open) > 1 ? $pick(array_values(array_diff($open, [$wi]))) : $wi;
        $nested = function (int $target, bool $unlock) use (&$windows, &$hit, $send, $db) {
            return function () use (&$windows, &$hit, $send, $db, $target, $unlock) {
                if ($hit++) return;
                if ($unlock) $db->exec('UPDATE atpc_pub SET lock_until = 0');   // Hochladen dauerte länger als die Sperre
                $windows[-1] = ['open' => false, 'sending' => $windows[$target]['parts']];
                $send($target);
            };
        };
        switch ($fault) {
            case 'fehler': $GLOBALS['FAKE'] = ['fail_at' => $at]; break;
            case 'verloren': $GLOBALS['FAKE'] = ['lose_at' => $at]; break;
            case 'nicht_angekommen': $GLOBALS['FAKE'] = ['drop_at' => $at]; break;
            case 'nachsehen_weg': $GLOBALS['FAKE'] = [(mt_rand(0, 1) ? 'lose_at' : 'drop_at') => $at, 'http' => [AF_PDS . '/xrpc/com.atproto.repo.getRecord' => ['code' => 502, 'headers' => [], 'body' => '']]]; break;
            case 'absturz': case 'tot':
                $n2 = mt_rand(0, 3);
                $GLOBALS['__af_hook'] = function () use (&$n2) { if ($n2-- === 0) throw new RuntimeException('Absturz'); };
                break;
            case 'token': $expire(); break;
            case 'token_plc': $expire(); $GLOBALS['FAKE'] = ['http' => [$plc => ['code' => 500, 'headers' => [], 'body' => '']]]; break;
            case 'plc_mitte':
                $n2 = mt_rand(0, 2);
                $GLOBALS['__af_hook'] = function () use (&$n2, $plc) { if ($n2-- !== 0) return; $s = af_state(); $s['access'] = 'anders'; af_state($s); $GLOBALS['FAKE'] = ['http' => [$plc => ['code' => 500, 'headers' => [], 'body' => '']]]; };
                break;
            case 'anmeldung_weg': $expire(); $GLOBALS['FAKE'] = ['refresh_dead' => true]; break;
            case 'antwort_weg': $net = 'weg'; if (mt_rand(0, 1)) $GLOBALS['FAKE'] = [$pick(['fail_at', 'lose_at', 'drop_at']) => $at]; break;
            case 'gesperrt': $net = 'gesperrt'; break;
            case 'bremse': $GLOBALS['FAKE'] = ['rate' => true]; break;
            case 'abgelehnt': $GLOBALS['FAKE'] = ['deny_at' => $at]; break;
            case 'verzeichnis_weg_spaeter': $expire(); $GLOBALS['FAKE'] = ['http' => [$plc => ['code' => 500, 'headers' => [], 'body' => '']]]; break;
            case 'doppelklick': $GLOBALS['__af_hook'] = $nested($wi, false); break;
            case 'zweites_fenster': $GLOBALS['__af_hook'] = $nested($other, false); break;
            case 'sperre_alt': $GLOBALS['__af_hook'] = $nested(mt_rand(0, 1) ? $wi : $other, true); break;
        }
        $send($wi, $net);
        unset($windows[-1]);
        $db->exec('UPDATE atpc_session SET pause_until = 0');
        if ($fault === 'tot') $db->exec('UPDATE atpc_pub SET lock_until = 0');
        if ($fault === 'anmeldung_weg' && atpc_accounts($OWN)[0]['state'] !== 'ok') { $GLOBALS['FAKE'] = []; atpc_start($OWN, AF_HANDLE, 's', true); $unrate(); $id2 = atpc_finish($OWN, ['state' => af_state()['par']['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'], 's')['id']; if ($id2 !== $id) $broken[] = 'Testaufbau: andere Konto-Nummer'; }
        $check();
    }
    // am Ende: jedes noch offene Fenster ohne Störung zu Ende bringen
    $GLOBALS['FAKE'] = []; unset($GLOBALS['__af_hook']); $db->exec('UPDATE atpc_pub SET lock_until = 0');
    foreach (array_keys($windows) as $wi) { for ($k = 0; $k < 3 && $windows[$wi]['open'] && !$broken; $k++) { $send($wi); $check(); } }
    if (microtime(true) - $start > 25 && !$alle) { $run++; break; }
}
if ($alle) { foreach ($broken as $b) { $k = explode(':', $b)[0]; $found[$k] = ($found[$k] ?? 0) + 1; } echo "gefunden in $run Abläufen: " . json_encode($found, JSON_UNESCAPED_UNICODE) . "\n"; }
$secs = round(microtime(true) - $start, 1);
if ($broken) { echo "Startwert $seed, Ablauf " . ($run - 1) . ":\n  " . implode("\n  ", $log) . "\n"; }
t(!$broken, 'nie doppelt, nie ein anderer Text als bestätigt, nie „Gesendet“ ohne den Text online' . ($broken ? ': ' . implode(' | ', array_slice($broken, 0, 3)) : ''));
t($run >= 100 && ($count['ok'] ?? 0) > 50, "Umfang: $run Abläufe, " . ($count['ok'] ?? 0) . " mal „Gesendet“ in $secs s");
$missing = array_filter(array_merge($faults, ['anders', 'abgelaufen']), fn($f) => empty($count[$f]));
t($missing === [], 'jede Störung kam vor' . ($missing ? ', fehlt: ' . implode(',', $missing) : ''));
echo $fails ? "\n$fails von $n Tests FEHLGESCHLAGEN\n" : "\nAlle $n Tests bestanden\n";
exit($fails ? 1 : 0);
