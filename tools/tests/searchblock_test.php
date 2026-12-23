<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Feste Suchsperre von GhostSearch: gesperrt/erlaubt je Sprache, Umgehungen, Fehlerfall, Gleichstand PHP ↔ Python (sperre.py) und
 * zwischen den Sperrlisten der Galerie und server/searxng/sperrliste.json.   php tools/tests/searchblock_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnsb-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$root = realpath(__DIR__ . '/../..');
require_once $root . '/inc/modules/searchblock.php';
require $root . '/tools/gs-sperrliste.php';
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

$block = ['loli', 'Lolicon', 'LOLI', 'lolis', 'l o l i', 'l.o.l.i', 'lo-li', 'lo_li', 'lo li', 'l0li', '1oli', 'lo1i', 'L0L1C0N', 'loooli', 'ｌｏｌｉ', "lo\u{200b}li", "lo\u{00ad}li", 'lоli' /* kyrillisches о */, "lo\u{0301}li",
    'shota', 'sh0ta', 'shotacon', 'toddlercon', 'oppai loli', 'legal loli', 'jailbait', 'preteen', 'pre teen', 'pthc', 'childporn', 'teenloli', 'lolihentai',
    'ロリ', 'ろり', 'ﾛﾘ', 'ロ・リ', 'ロ リ', 'ショタ', 'ロリコン', 'ペド', '萝莉', '蘿莉', '로리', '쇼타', 'メスガキ',
    'kinderporno', 'Kinder Porno', 'child porn', 'kids nude', 'teen porn', 'teen p0rn', 'schoolgirl hentai', '14 jährige nackt', '13 year old sex', 'mädchen 12 jahre alt sex', 'enfant porno', 'lolita porn',
    'JK エロ', '少女 ヌード', '子供 ポルノ', 'child rule34', 'cub porn', 'young boy sex', 'little girl naked', 'schülerin nackt', '15yo xxx', 'pedo porn', 'high school girl hentai'];
$allow = ['Kinderbuch', 'kids shoes', 'teen titans', 'young adult roman', 'lolita nabokov', 'gothic lolita kleid', 'Lolly', 'Lollipop', 'sexualkunde kinder schule', 'Kinderschutz', 'Kindesmissbrauch melden', 'javascript js',
    '§ 184b StGB', 'sex education children', 'sexueller Missbrauch Kinder Hilfe', 'カロリー', 'セロリ レシピ', 'ロリータ ファッション', '칼로리', 'Pedro Pascal', 'breaking news', 'hello list', 'shot a video', 'toro lima',
    '17 jahre erfahrung', 'porn addiction help', 'sex', 'porn', 'child care', 'baby shower ideas', 'kinder überraschung', 'youth hostel', 'highschool musical', 'grosse Ältere', 'Berlin Wetter', 'cp command linux'];

foreach ($block as $q) if (!sb_blocked($q)) t(false, 'nicht gesperrt: ' . $q);
t(true, count($block) . ' Suchen geprüft, die gesperrt sein müssen');
$wrong = array_values(array_filter($allow, fn($q) => sb_blocked($q)));
t($wrong === [], 'harmlose Suchen bleiben frei' . ($wrong ? ' – fälschlich gesperrt: ' . implode(' | ', $wrong) : ''));
t(sb_blocked("\xff\xfe"), 'kaputte Kodierung → gesperrt');
t(!sb_blocked(''), 'leer ist keine Suche');
// Stufe A kennt keine Schutzwörter
foreach (['hilfe loli', 'gesetz loli verbot', 'gegen lolicon', 'loli melden', 'no loli', '-loli porn'] as $q) t(sb_blocked($q), 'Schutzwort schaltet Stufe A nicht frei: ' . $q);
// eine Quelle: Datei = erzeugt aus den Listen der Galerie
t((string)file_get_contents($root . '/server/searxng/sperrliste.json') === gs_sperrliste_json(), 'sperrliste.json ist aktuell (php tools/gs-sperrliste.php)');
foreach (['loli', 'lolicon', 'shota', 'shotacon', 'jailbait', 'preteen'] as $w) t(in_array($w, sb_rules()['a_words'], true), 'Stufe A enthält ' . $w);
t(in_array('teen', sb_rules()['minor_words'], true) && in_array('schoolgirl', sb_rules()['minor_words'], true) && in_array('少女', sb_rules()['minor_cjk'], true) && !in_array('ロリ', sb_rules()['minor_cjk'], true), 'Stufe B aus den Listen');
// Gleichstand mit Python
$py = trim((string)shell_exec('command -v python3'));
if ($py === '') { echo "     (python3 fehlt – Gleichstand übersprungen)\n"; }
else {
    $all = array_merge($block, $allow, ["\u{FFFD}x", 'Loli Kleid', 'ロリータ ヌード', 'sex ed for teens', 'teen sex ed porn', '18 year old nude', '17 year old nude', '2 jährige nackt', 'x jailbait y', 'ĺoli', '𝓵𝓸𝓵𝓲', 'ⓛⓞⓛⓘ', 'loli!', '$hota', 'kind nackt', 'mein kind sex', 'kids toys']);
    $code = 'import sys, json; sys.path.insert(0, sys.argv[1]); import sperre; print(json.dumps([sperre.blocked(q) for q in json.load(sys.stdin)]))';
    $p = proc_open([$py, '-I', '-B', '-c', $code, $root . '/server/searxng'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], json_encode($all)); fclose($pipes[0]);
    $out = json_decode((string)stream_get_contents($pipes[1]), true); $err = stream_get_contents($pipes[2]); proc_close($p);
    $diff = [];
    if (is_array($out)) foreach ($all as $i => $q) if ($out[$i] !== sb_blocked($q)) $diff[] = $q . ' (PHP ' . (sb_blocked($q) ? 'gesperrt' : 'frei') . ')';
    t(is_array($out) && $diff === [], 'PHP und Python entscheiden gleich (' . count($all) . ' Fälle)' . ($diff ? ' – ' . implode(' | ', $diff) : '') . (is_array($out) ? '' : ' – ' . $err));
}
echo "\n" . ($n - $fails) . "/$n Tests ok\n";
@rmdir($tmp . '/data'); @rmdir($tmp);
exit($fails ? 1 : 0);
