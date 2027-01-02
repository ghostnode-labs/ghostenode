<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky, Sende-Ablauf als Zufallstest: viele Abläufe mit Abbruch und Fehler an jeder Stelle, abgelaufenem Token, zweitem Fenster,
 * Doppelklick, Entwurf laden und Aufräumen. Die Fenster verhalten sich wie inc/data/ghostsky/schreiben.js. Fester Startwert.
 * Nie ein Beitrag doppelt, nie ein anderer Text als der zuletzt bestätigte, nie „Gesendet“ ohne dass genau dieser Text online ist.
 * Nur Attrappen.   php tools/tests/ghostsky_senden_zufall_test.php [Startwert] [Abläufe]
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
$posts = function (): array { $o = []; foreach (af_state()['records'] ?? [] as $k => $r) if (str_starts_with($k, 'app.bsky.feed.post/')) $o[$k] = (string)$r['text']; return $o; };
$text = function (int $line, int $i) use (&$version): string { return 'L' . $line . '-p' . $i . '-v' . (++$version); };
$api = function (string $act, array $in) use (&$me, $id, $unrate) { $unrate(); atpc_cache_drop($id); return gsw_write_api($me, $act, $in + ['konto' => $id], []); };
$newWindow = function () use (&$lineage, $text): array {
    $line = ++$lineage; $parts = [];
    for ($i = 0, $k = mt_rand(1, 3); $i < $k; $i++) $parts[] = $text($line, $i);
    return ['line' => $line, 'parts' => $parts, 'einmal' => bin2hex(random_bytes(16)), 'frozen' => false, 'draft' => 0, 'stand' => '', 'open' => true,
        'gate' => mt_rand(0, 3) ? 'all' : 'none', 'quotes' => mt_rand(0, 3) ? '1' : '0'];
};
$save = function (array &$w) use ($api): void {
    $d = ['parts' => array_map(fn($x) => ['text' => $x, 'card' => '', 'media' => []], $w['parts']), 'einmal' => $w['einmal'], 'gate' => $w['gate'], 'quotes' => $w['quotes'], 'labels' => '', 'lang' => 'de'];
    $j = $api('draft_save', ['id' => $w['draft'], 'data' => json_encode($d)]);
    if (!empty($j['ok'])) $w['draft'] = $j['id'];
};
/** wie submit() in schreiben.js; $net: 'ok' | 'weg' (Antwort kommt nicht an) | 'gesperrt' (Seite antwortet ohne Felder) */
$send = function (int $wi, string $net = 'ok') use (&$windows, &$log, &$broken, &$count, $save, $api, $posts): void {
    $w = $windows[$wi];
    if (!$w['open']) return;
    $save($w); $windows[$wi]['draft'] = $w['draft'];
    $in = ['einmal' => $w['einmal'], 'draft' => $w['draft'], 'stand' => $w['stand'], 'parts' => json_encode(array_map(fn($x) => ['text' => $x], $w['parts'])),
        'gate' => $w['gate'], 'quotes' => $w['quotes'], 'labels' => '', 'lang' => 'de', 'reply' => '', 'quote' => ''];
    $before = $posts();
    $j = $net === 'gesperrt' ? ['ok' => false] : $api('publish', $in);
    // 2. nie ein anderer Text als der bestätigte
    foreach (array_diff_key($posts(), $before) as $x) {
        $ok = in_array($x, $w['parts'], true);
        foreach ($windows as $o) $ok = $ok || in_array($x, $o['sending'] ?? [], true);   // verschachtelter zweiter Klick
        if (!$ok) $broken[] = 'anderer Text gesendet: ' . $x . ' statt ' . implode(',', $w['parts']);
    }
    if ($net === 'weg') $j = ['ok' => false, 'resume' => true];
    $log[] = 'F' . $wi . ' sendet ' . implode(',', $w['parts']) . ' → ' . ($j['ok'] ?? false ? 'Gesendet' : ($j['error'] ?? 'nichts') . ' resume=' . var_export($j['resume'] ?? null, true));
    if (!empty($j['ok'])) {
        $count['ok'] = ($count['ok'] ?? 0) + 1;
        foreach ($w['parts'] as $x) if (!in_array($x, $posts(), true)) $broken[] = '„Gesendet“, aber nicht online: ' . $x;
        $windows[$wi]['open'] = false;
        return;
    }
    if (!empty($j['stand'])) { $windows[$wi]['stand'] = $j['stand']; $windows[$wi]['parts'] = $j['texte']; $count['anders'] = ($count['anders'] ?? 0) + 1; }
    if (!isset($j['resume'])) return;
    $windows[$wi]['frozen'] = $j['resume'];
    if ($j['resume']) $save($windows[$wi]);
};
$check = function () use (&$broken, $posts): void {
    // 1. nie doppelt: je Fenster-Herkunft und Teil höchstens ein Beitrag
    $seen = [];
    foreach ($posts() as $x) { $k = preg_replace('/-v\d+$/', '', $x); if (isset($seen[$k])) $broken[] = 'doppelt: ' . $seen[$k] . ' und ' . $x; $seen[$k] = $x; }
};
$wipe = function () { $s = af_state(); unset($s['records'], $s['writes'], $s['creates']); af_state($s); };

$faults = ['keiner', 'keiner', 'keiner', 'fehler', 'verloren', 'nicht_angekommen', 'absturz', 'tot', 'token', 'token_plc', 'plc_mitte', 'nachsehen_weg', 'antwort_weg', 'gesperrt', 'doppelklick', 'zweites_fenster', 'sperre_alt', 'anmeldung_weg'];
$start = microtime(true);
for ($run = 0; $run < $runs && !$broken; $run++) {
    $db->exec('DELETE FROM atpc_pub'); $db->exec('DELETE FROM atpc_draft'); $db->exec('UPDATE atpc_session SET pause_until = 0');
    set_setting('gsw_day_' . $OWN, '');
    $wipe(); $log = [];
    $windows = [$newWindow()];
    for ($step = 0, $steps = mt_rand(3, 9); $step < $steps && !$broken; $step++) {
        $GLOBALS['FAKE'] = []; unset($GLOBALS['__af_hook']);
        $open = array_keys(array_filter($windows, fn($w) => $w['open']));
        $todo = $open ? $pick(['senden', 'senden', 'senden', 'senden', 'aendern', 'sichern', 'laden', 'aufraeumen', 'teil_weg', 'neues_fenster']) : $pick(['laden', 'neues_fenster', 'aufraeumen']);
        $wi = $open ? $pick($open) : 0;
        if ($todo === 'neues_fenster') { if (count($windows) < 4) $windows[] = $newWindow(); continue; }
        if ($todo === 'aendern') { if (!$windows[$wi]['frozen']) { $i = mt_rand(0, count($windows[$wi]['parts']) - 1); $windows[$wi]['parts'][$i] = $text($windows[$wi]['line'], $i); $log[] = 'F' . $wi . ' ändert Teil ' . $i; } continue; }
        if ($todo === 'teil_weg') { if (!$windows[$wi]['frozen'] && count($windows[$wi]['parts']) > 1) array_pop($windows[$wi]['parts']); continue; }
        if ($todo === 'sichern') { $save($windows[$wi]); continue; }
        if ($todo === 'aufraeumen') { $clock += 200000; $GLOBALS['__atpc_now'] = time() + $clock; atpc_purge(); $log[] = 'Aufräumen'; continue; }
        if ($todo === 'laden') {
            $rows = gsw_draft_rows($OWN);
            if (!$rows || count($windows) >= 5) continue;
            $j = $api('draft_load', ['id' => $pick($rows)['id']]);
            if (empty($j['ok'])) continue;
            $p = array_column($j['data']['parts'], 'text');
            if (!preg_match('/^L(\d+)-/', $p[0], $m)) continue;
            $w = ['line' => (int)$m[1], 'parts' => $p, 'einmal' => $j['data']['einmal'] ?: bin2hex(random_bytes(16)), 'frozen' => !empty($j['stand']), 'draft' => $j['id'], 'stand' => '', 'open' => true, 'gate' => $j['data']['gate'], 'quotes' => $j['data']['quotes']];
            // „Sende-Stand abgelaufen, bitte prüfen“: sie sieht nach und schreibt, was noch fehlt, neu
            if (!empty($j['hinweis'])) { $w['line'] = ++$lineage; foreach ($w['parts'] as $i => $x) $w['parts'][$i] = $text($w['line'], $i); $count['abgelaufen'] = ($count['abgelaufen'] ?? 0) + 1; }
            $windows[] = $w; $log[] = 'Entwurf geladen → F' . (count($windows) - 1);
            continue;
        }
        // senden
        $fault = $pick($faults);
        $count[$fault] = ($count[$fault] ?? 0) + 1;
        $log[] = 'F' . $wi . ': ' . $fault;
        $at = (int)(af_state()['creates'] ?? 0) + mt_rand(1, 4);   // an welcher Stelle (Beitrag, Regel, Sperre)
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
            case 'doppelklick': $GLOBALS['__af_hook'] = $nested($wi, false); break;
            case 'zweites_fenster': $GLOBALS['__af_hook'] = $nested($other, false); break;
            case 'sperre_alt': $GLOBALS['__af_hook'] = $nested(mt_rand(0, 1) ? $wi : $other, true); break;
        }
        $send($wi, $net);
        unset($windows[-1]);
        if ($fault === 'tot') $db->exec('UPDATE atpc_pub SET lock_until = 0');
        if ($fault === 'anmeldung_weg' && atpc_accounts($OWN)[0]['state'] !== 'ok') { $GLOBALS['FAKE'] = []; atpc_start($OWN, AF_HANDLE, 's', true); $unrate(); $id2 = atpc_finish($OWN, ['state' => af_state()['par']['state'], 'iss' => AF_AS, 'code' => 'CODE-OK'], 's')['id']; if ($id2 !== $id) $broken[] = 'Testaufbau: andere Konto-Nummer'; }
        $check();
    }
    // am Ende: jedes noch offene Fenster ohne Störung zu Ende bringen
    $GLOBALS['FAKE'] = []; unset($GLOBALS['__af_hook']); $db->exec('UPDATE atpc_pub SET lock_until = 0');
    foreach (array_keys($windows) as $wi) { for ($k = 0; $k < 2 && $windows[$wi]['open'] && !$broken; $k++) { $send($wi); $check(); } }
    if (microtime(true) - $start > 25) { $run++; break; }
}
$secs = round(microtime(true) - $start, 1);
if ($broken) { echo "Startwert $seed, Ablauf " . ($run - 1) . ":\n  " . implode("\n  ", $log) . "\n"; }
t(!$broken, 'nie doppelt, nie ein anderer Text als bestätigt, nie „Gesendet“ ohne den Text online' . ($broken ? ': ' . implode(' | ', array_slice($broken, 0, 3)) : ''));
t($run >= 100 && ($count['ok'] ?? 0) > 50, "Umfang: $run Abläufe, " . ($count['ok'] ?? 0) . " mal „Gesendet“ in $secs s");
$missing = array_filter(array_merge($faults, ['anders', 'abgelaufen']), fn($f) => empty($count[$f]));
t($missing === [], 'jede Störung kam vor' . ($missing ? ', fehlt: ' . implode(',', $missing) : ''));
echo $fails ? "\n$fails von $n Tests FEHLGESCHLAGEN\n" : "\nAlle $n Tests bestanden\n";
exit($fails ? 1 : 0);
