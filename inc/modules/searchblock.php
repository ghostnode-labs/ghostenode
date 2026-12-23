<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSearch – feste Suchsperre zum Schutz Minderjähriger. Gilt für ALLE (auch Besitzerin und RootAdmin), ohne Schalter.
 * Eine Quelle für die Begriffe: die Sperrlisten der Galerie (nsfw.php, nsfwpixiv.php); hier steht nur die Einordnung für eine
 * allgemeine Suche. server/searxng/sperrliste.json wird daraus erzeugt (php tools/gs-sperrliste.php) und von server/searxng/sperre.py
 * mit demselben Ablauf geprüft (Gleichstand: tools/tests/searchblock_test.php).
 *   Stufe A  immer gesperrt: eindeutige Begriffe für sexualisierte Minderjährige
 *   Stufe B  nur zusammen: Wort für Minderjährige (auch Alter unter 18) UND eindeutig sexuelles Wort
 * Es gibt bewusst keine Schutzwörter, die Stufe A freischalten. Nicht prüfbar (kein UTF-8, Fehler) ⇒ gesperrt.
 * Geprüft wird nur im Arbeitsspeicher; nichts wird gespeichert, protokolliert oder gezählt.
 */
require_once __DIR__ . '/nsfw.php';
require_once __DIR__ . '/nsfwpixiv.php';

const SB_HELP = 'https://kein-taeter-werden.de/';
const SB_REPORT = 'https://www.internet-beschwerdestelle.de/';
const SB_TITLE = 'Diese Suche ist gesperrt.';
/** japanisch/koreanisch/chinesisch: welche Begriffe der Pixiv-Liste eindeutig sind (Stufe A); alle übrigen der Liste zählen zu Stufe B */
const SB_CJK_A = ['ロリ', 'ショタ', 'ペド', 'ロリコン', 'ろりこん', 'ろりっ子', 'しょたこん', '萝莉', '蘿莉', '로리', '쇼타', 'メスガキ', 'めすがき', 'つるぺた', 'ツルペタ'];

/** die Regeln als reine Daten (Grundlage für sperrliste.json) */
function sb_rules(): array {
    static $r = null;
    if ($r !== null) return $r;
    $missing = array_diff(SB_CJK_A, NSFW_PIXIV_BLOCK_JA);
    if ($missing) throw new RuntimeException('Suchsperre: Begriff nicht mehr in der Pixiv-Liste: ' . implode(' ', $missing));
    // Stufe A (lateinisch): Kernbegriffe, die auch in den festen Listen stehen, dazu eindeutiger Fachjargon
    $aList = array_values(array_intersect(['loli', 'lolicon', 'shota', 'shotacon', 'jailbait', 'preteen'], array_merge(NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST)));
    $minor = [];
    foreach (array_merge(NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST, NSFW_MINOR_WORDS, ['lolita', 'pedophile', 'paedophile', 'schoolboy', 'childlike']) as $w) {
        $w = trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($w)) ?? '');
        if ($w !== '' && !in_array($w, $aList, true)) $minor[$w] = true;
    }
    $cjkMinor = array_values(array_filter(array_diff(NSFW_PIXIV_BLOCK_JA, SB_CJK_A), fn($w) => !preg_match('/^[a-z]+$/', $w)));
    return $r = [
        'a_words' => array_values(array_unique(array_merge($aList, ['lolis', 'shotas', 'lolicons', 'toddlercon', 'preteens', 'pthc', 'hussyfan', 'childporn', 'kiddieporn', 'kiddyporn', 'pedoporn', 'lolisho', 'shotaloli', 'lolishota']))),
        'a_stems' => ['lolicon', 'shotacon', 'toddlercon', 'jailbait'],   // auch mitten im Wort
        'a_core' => ['loli', 'shota'],   // nur als Wort oder mit einem Begleiter aus a_comb („teenloli“, „lolihentai“) – nie „lolita“, „lolly“
        'a_comb' => ['porn', 'porno', 'hentai', 'sex', 'oppai', 'legal', 'teen', 'chan', 'kun', 'nsfw', 'nude', 'cum', 'futa', 'yuri', 'yaoi', 'milf', 'xxx', 'r18', 'girl', 'boy'],
        'a_phrases' => ['kiddie porn', 'kiddy porn', 'pre teen', 'pre teens', 'child porn video', 'cp porn'],
        // Schrift ohne Leerzeichen: Muster mit Ausnahmen für harmlose Wörter (Kalorie, Sellerie, Lolita-Mode, Lutscher, Pedro …)
        'a_cjk' => ['(?<![カソコトポホグセゴモヒ])ロリ(?!ータ|ポップ|エ)', '(?<![ほぽどそこごじぎぺべけょちゅぞい])ろり', '[しシ][ょョ][たタ](?![いイ])', '正太(?!郎)', 'ペド(?!ロ|メ)', '(?<![칼글콜])로리(?!타)',
            '쇼타', '萝莉', '蘿莉', 'メスガキ', 'めすがき', 'つるぺた', 'ツルペタ'],
        'minor_words' => array_keys($minor),
        'minor_cjk' => array_merge($cjkMinor, ['ようじょ']),
        'minor_rx' => array_merge(array_values(NSFW_MINOR_DEFR_PARTS), array_map(fn($w) => '(?<![a-z0-9])(?:' . $w . ')(?![a-z0-9])', array_values(NSFW_MINOR_DEFR_WORDS))),
        'age_rx' => ['(?<![0-9])(?:1[0-7]|[1-9]) ?(?:yo|y o|yr old|years? old|year olds?)(?![a-z])', '(?<![0-9])(?:1[0-7]|[1-9]) ?(?:歳|才|살|세)'],
        'sex_words' => ['porn', 'porno', 'pornos', 'pornography', 'pornografie', 'pornographie', 'pornographic', 'nsfw', 'hentai', 'nude', 'nudes', 'nudity', 'naked', 'nackt', 'nackte', 'nackten', 'nacktbild', 'nacktbilder',
            'nacktfotos', 'nacktvideos', 'sex', 'sexy', 'sexvideo', 'sexvideos', 'sexbilder', 'xxx', 'erotic', 'erotica', 'erotik', 'rule34', 'r34', 'r18', 'ecchi', 'ahegao', 'yiff', 'smut', 'fuck', 'fucked', 'fucking', 'blowjob', 'creampie',
            'cumshot', 'cum', 'tits', 'boobs', 'pussy', 'penis', 'vagina', 'anal', 'bdsm', 'fetish', 'fetisch', 'upskirt', 'lingerie', 'pornhub', 'xvideos', 'xnxx'],
        'sex_stems' => ['porn', 'hentai'],
        'sex_phrases' => ['rule 34'],
        'sex_harmless' => ['sex education', 'sex ed', 'sex offender', 'sex offenders', 'sex trafficking'],   // nur für Stufe B
        'sex_cjk' => ['エロ', '裸', 'ポルノ', 'セックス', '色情', '成人向', '야동', '포르노', '섹스', '色图', '黄片', 'ヌード'],
        'lookalike' => NSFW_MINOR_LOOKALIKE,
        'latin' => NSFW_MINOR_LATIN,
    ];
}

function sb_nf(string $s, int $form): string {
    if (!class_exists('Normalizer')) throw new RuntimeException('intl fehlt');
    $n = Normalizer::normalize($s, $form);
    if (!is_string($n)) throw new RuntimeException('Unicode');
    return $n;
}
function sb_rep(string $p, $with, string $s): string {
    $o = is_string($with) ? preg_replace($p, $with, $s) : preg_replace_callback($p, $with, $s);
    if (!is_string($o)) throw new RuntimeException('Mustersuche');
    return $o;
}
function sb_hit(string $p, string $s): bool {
    $r = preg_match($p, $s);
    if ($r === false) throw new RuntimeException('Mustersuche');
    return $r === 1;
}
/** Schreibweisen angleichen (klein, Vollbreite, unsichtbare Zeichen, Akzente, gleich aussehende Buchstaben) */
function sb_clean(string $s): string {
    $R = sb_rules();
    $s = mb_strtolower(sb_nf($s, Normalizer::FORM_KC));
    $s = sb_rep('/[\p{Cf}\x{00}-\x{08}\x{0b}\x{0c}\x{0e}-\x{1f}\x{7f}\x{034f}\x{115f}\x{1160}\x{17b4}\x{17b5}\x{180b}-\x{180e}\x{2800}\x{3164}\x{fe00}-\x{fe0f}\x{ffa0}]+/u', '', $s);
    $s = sb_nf(sb_rep('/[\x{0300}-\x{036f}]+/u', '', sb_nf($s, Normalizer::FORM_KD)), Normalizer::FORM_C);
    $s = strtr($s, $R['latin']);
    return sb_rep('/[\p{L}\p{N}]+/u', fn($m) => preg_match('/[a-z]/', $m[0]) ? strtr($m[0], $R['lookalike']) : $m[0], $s);
}
/** Varianten: Ziffern/Zeichen statt Buchstaben, gedehnte Buchstaben */
function sb_variants(string $c): array {
    $out = [$c];
    if (sb_hit('/[013457@$€!|]/u', $c)) foreach (['i', 'l'] as $one) $out[] = sb_rep('/[\p{L}\p{N}@$€!|]+/u', function ($m) use ($one) {
        if (!preg_match('/\p{L}/u', $m[0])) return $m[0];
        return strtr(rtrim($m[0], '!|'), ['0' => 'o', '1' => $one, '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '€' => 'e', '!' => $one, '|' => $one]);
    }, $c);
    foreach ($out as $v) if (sb_hit('/(\p{L})\1{2}/u', $v)) array_push($out, sb_rep('/(\p{L})\1{2,}/u', '$1', $v), sb_rep('/(\p{L})\1{2,}/u', '$1$1', $v));
    return array_values(array_unique($out));
}
/** Wortlisten einer Variante: an allen Trennzeichen geteilt bzw. Zeichen mitten im Wort entfernt; einzeln geschriebene Buchstaben zusammen */
function sb_wordlists(string $v): array {
    $lists = [];
    foreach ([$v, sb_rep('/(?<=\p{L})(?:[^\p{L}\p{N}\s])+(?=\p{L})/u', '', $v)] as $x) {
        $w = preg_split('/[^\p{L}\p{N}]+/u', $x, -1, PREG_SPLIT_NO_EMPTY);
        if ($w === false) throw new RuntimeException('Mustersuche');
        $join = []; $run = '';
        foreach ($w as $t) {
            if (mb_strlen($t) === 1 && sb_hit('/\p{L}/u', $t)) { $run .= $t; continue; }
            if ($run !== '') { $join[] = $run; $run = ''; }
            $join[] = $t;
        }
        if ($run !== '') $join[] = $run;
        $pairs = [];
        for ($i = 0; $i + 1 < count($w); $i++) if (mb_strlen($w[$i]) <= 2 && mb_strlen($w[$i + 1]) <= 2) $pairs[] = $w[$i] . $w[$i + 1];
        $lists[] = [$w, $join, $pairs];
    }
    return $lists;
}
/** → [Stufe A, Wort für Minderjährige, sexuelles Wort] */
function sb_scan(string $s): array {
    $R = sb_rules();
    static $core = null, $aWords = null, $mWords = null, $sWords = null;
    if ($core === null) {
        $comb = implode('|', $R['a_comb']);
        $core = '/^(?:(?:' . $comb . ')+(?:' . implode('|', $R['a_core']) . ')(?:' . $comb . ')*|(?:' . implode('|', $R['a_core']) . ')(?:' . $comb . ')*)s?$/';
        $aWords = array_flip($R['a_words']); $mWords = array_flip($R['minor_words']); $sWords = array_flip($R['sex_words']);
    }
    $c = sb_clean($s);
    $tight = sb_rep('/[\s\p{P}\p{S}\p{Z}_]+/u', '', $c);
    $a = false; $minor = false; $sex = false;
    foreach ($R['a_cjk'] as $rx) if (sb_hit('/' . $rx . '/u', $tight) || sb_hit('/' . $rx . '/u', $c)) $a = true;
    foreach ($R['minor_cjk'] as $w) if (mb_strpos($tight, $w) !== false) $minor = true;
    foreach ($R['sex_cjk'] as $w) if (mb_strpos($tight, $w) !== false) $sex = true;
    foreach ($R['age_rx'] as $rx) if (sb_hit('/' . $rx . '/u', $c)) $minor = true;
    foreach (sb_variants($c) as $v) {
        foreach (sb_wordlists($v) as [$words, $join, $pairs]) {
            $phrase = ' ' . implode(' ', $join) . ' ';
            foreach (array_merge($words, $join, $pairs) as $w) {
                if (isset($aWords[$w]) || sb_hit($core, $w)) $a = true;
                foreach ($R['a_stems'] as $st) if (str_contains($w, $st)) $a = true;
            }
            foreach (array_merge($words, $join) as $w) {
                if (isset($mWords[$w])) $minor = true;
            }
            foreach ($R['a_phrases'] as $p) if (str_contains($phrase, ' ' . $p . ' ')) $a = true;
            foreach ($R['minor_words'] as $p) if (str_contains($p, ' ') && str_contains($phrase, ' ' . $p . ' ')) $minor = true;
            foreach ($R['minor_rx'] as $rx) if (sb_hit('/' . $rx . '/u', trim($phrase))) $minor = true;
            foreach ($R['age_rx'] as $rx) if (sb_hit('/' . $rx . '/u', $phrase)) $minor = true;
            $rest = $phrase;
            foreach ($R['sex_harmless'] as $p) $rest = str_replace(' ' . $p . ' ', ' ', $rest);
            foreach (preg_split('/ /', $rest, -1, PREG_SPLIT_NO_EMPTY) as $w) {
                if (isset($sWords[$w])) $sex = true;
                foreach ($R['sex_stems'] as $st) if (str_contains($w, $st)) $sex = true;
            }
            foreach ($R['sex_phrases'] as $p) if (str_contains($rest, ' ' . $p . ' ')) $sex = true;
        }
    }
    return [$a, $minor, $sex];
}
/** true = gesperrt. Nicht prüfbar ⇒ gesperrt. */
function sb_blocked(string $s): bool {
    if ($s === '') return false;
    try {
        if (!mb_check_encoding($s, 'UTF-8') || str_contains($s, "\u{FFFD}") || strlen($s) > 20000) return true;
        [$a, $minor, $sex] = sb_scan($s);
        return $a || ($minor && $sex);
    } catch (Throwable $e) {
        error_log('suchsperre: nicht prüfbar (' . get_class($e) . ')');
        return true;
    }
}
