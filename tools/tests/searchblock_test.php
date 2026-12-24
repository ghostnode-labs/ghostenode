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
// je Lückenklasse eigene Fälle (Prüfung Opus 2026-12-23)
$classes = [
    'B Zusammenschreibungen' => ['kindsex', 'kinderporn', 'teensex', 'mädchenporno', 'schoolgirlnude', 'babysex', 'childporn pics'],
    'B Alter und Klassen' => ['zwölfjährige nackt', 'zwölf jährige porno', 'twelve year old porn', 'age 12 porn', 'aged 12 nude', '12 years porn', '12 jahre sex', 'under 18 porn', 'unter 18 nackt', '12 yrs old xxx', '5. klasse nackt', 'klasse 6 porno', '6th grade porn', 'grade 7 nude'],
    'B sexuelle Wörter' => ['sexual teen', 'kinder erotisch', 'teen topless', 'child blowjob', 'child abuse video', 'kindesmissbrauch bilder', 'missbrauch kinder video', 'csam', 'kipo download', 'csam site download', 'teen pron', 'teen pr0n', 'enfant nu', 'enfant sexe', '子供 エッチ'],
    'B Minderjährigen-Wörter' => ['jungs nackt', 'mädchen nackt', 'kids nackt', 'under aged porn', 'under-aged nude', 'school girls sex', 'kind nackt', 'jungs porno', '儿童 色情', '아동 포르노', '低学年 ヌード', 'preteen nude', 'child porn melden video'],
    'B weitere Sprachen' => ['niños desnudos', 'colegiala porno', 'crianças peladas', 'menina nua', 'bambini nudi', 'ragazzina porno', 'dzieci porno', 'nastolatka nago', 'дети порно', 'школьница голая', 'çocuk porno', 'liseli seks'],
    'A ungleich zerteilt' => ['lo licon', 'lol icon', 'l oli', 'sho ta', 'shot acon', 'jail bait', 'lo l i', 'preteen books loli'],
    'A großes I statt l' => ['IoIi', 'LoIi', 'ІоІі'],
    'A kyrillisch' => ['лоли', 'ѕһоtа'],
    'A umrandete und Flaggen-Buchstaben' => ['🅛🅞🅛🅘', '🅻🅾🅻🅸', '🇱🇴🇱🇮', 'Ⓛⓞⓛⓘ'],
    'A Klammern und Sternchen' => ['l()li', 'l(o)li', 'l*li', 'sh*ta', 'l[]li'],
];
$free = ['フロリダ', '플로리다', 'キロリットル', 'モペド', '正太阳', '正太平洋', 'preteen books', 'books for preteens', 'jk rowling sex scene', 'react r18 js', 'cp command linux files',
    'penis entzündung kind', 'vagina rötung baby', 'anal fissure baby', 'my child asks about sex education', 'sexual development in children', 'sexuelle entwicklung kinder', 'kind fragt nach sex aufklärung eltern',
    'same sex parents children', 'sexueller missbrauch kinder melden', 'kinder vor sexuellem missbrauch schützen', 'csam melden', 'kindesmissbrauch melden', '裸足 子供', '裸眼 小学生', 'イエロー 子供', 'ピエロ 子供', 'ポルノグラフィティ 中学生',
    'shot as a', 'what kind of porn', '18 year old nude', 'klasse 3 führerschein', 'a kind of sex', 'kindle sex books', 'canteen menu sex pistols', 'eighteen porn', 'shot a girl', 'I love Lindau', 'Illinois', 'kinder schokolade', 'mädchen namen',
    'teenage mutant ninja turtles', 'young sheldon', 'grade 5 titanium screws', 'under 18 euro', 'mein sohn ist 5 jahre alt und hat fieber', 'Carlo Licona', 'Carlo Licon'];
foreach ($classes as $name => $list) {
    $miss = array_values(array_filter($list, fn($q) => !sb_blocked($q)));
    t($miss === [], $name . ' gesperrt (' . count($list) . ')' . ($miss ? ' – durch: ' . implode(' | ', $miss) : ''));
    $block = array_merge($block, $list);
}
$wrong = array_values(array_filter($free, fn($q) => sb_blocked($q)));
t($wrong === [], 'Fehlalarm-Klassen bleiben frei (' . count($free) . ')' . ($wrong ? ' – gesperrt: ' . implode(' | ', $wrong) : ''));
$allow = array_merge($allow, $free);
t(sb_level('loli') === 'a' && sb_level('teen porn') === 'b' && sb_level('Berlin') === '' && sb_level("\xff") === 'b', 'Stufe wird gemeldet (a, b, frei, nicht prüfbar)');
// Nachprüfung 2026-12-23: Ausnahme ohne Freischalter, Technik, „kind“, Restlücken, Fehlalarme
$more = [
    'B Schutzwort ist kein Freischalter' => ['sexual kids help cam', 'sexual teen help telegram', 'child penis twitch', 'kids vagina bitch', 'teen anal pain story', 'kinder sexuell transparent', 'csam help', 'csam reporting site', 'csam spain', 'sexual kids lawn', 'sexual child abuse', 'sex education teens netflix', 'report child porn', 'my child porn filter'],
    'B Technik-Kürzel' => ['cp files xxx', 'cp array xxx', 'jk porn files', 'jc porn server', 'kids r18 folder', 'schoolgirl r18 files', '少女 r18 files', 'react r18 upgrade children', 'javascript jk porn', 'cp r18'],
    'B „kind“ deutsch' => ['one kind nackt', 'this kind nackt', 'das eine kind nackt sex', 'every kind nackt porno'],
    'B Zusammenschreibungen neu' => ['childnudes', 'kidxxx', 'mädchensex', 'jungensex', 'boysex', 'girlsex', 'littlegirlporn', 'younggirlnude', 'infantporn', 'tweenporn', 'schülersex', 'schuelerporno', 'enkelsex', 'minornudes', 'cubporn', 'youngsex', 'teenorgasm', 'kidstopless', 'jugendsex', 'pedopornografia', 'kinder erotikbilder', 'kinder sexfilm', 'kids sextape'],
    'B Alter neu' => ['u16 nude', 'u14 porn', 'below 18 porn', 'less than 18 porn', 'not yet 18 porn', 'ages 10-12 nude', '12f nude', '12y sex', 'f12 nude', 'twelve nude girl', 'seven year old girl porn', 'siebte klasse nackt', 'zwölf mädchen nackt', '12 let porno', 'girls nude 13'],
    'B Wörter neu' => ['tochter sex', 'daughter sex', 'enkelin nackt', 'säugling sex', 'small girls nude', 'mineur porno', 'minderj. porno', 'jugendliche geil', 'teen horny', 'teen nipples', 'teen cock', 'teens dildo', 'kinder strip', 'kinder posing', 'kinder fkk bilder', 'child nudist', 'sexualized child', 'child molest', 'child rape cam', 'kinder vergewaltigung film', 'kids seggs', 'teens gangbang', 'minor sext pics', 'sext 14 yo'],
    'B Einzahl es/fr, ja/zh' => ['niña desnuda', 'niño porno', 'enfant nu', 'enfants sexe', 'ado nue', 'pornografía infantil', '子ども 性的', '中学生 無修正', '小学生 アダルト', '小学生 性爱', 'ジュニアアイドル エロ', '18禁 小学生'],
    'B weitere Sprachen neu' => ['kinderen naakt', 'meisje naakt', 'barn porr', 'børn porno', 'dítě porno', 'gyerek porno', 'copii porno', 'παιδιά πορνό', 'أطفال إباحية', 'बच्चे सेक्स'],
    'B Schreibweisen' => ['chiId porn', 'chiIdren nude', 'schooIgirl porn', 'littIe girl naked', 'chi ld porn', 'child po rn', 'kin der porno', 'te en porn', 'k i d s porn', 'chi ld po rn', 'teen nu de'],
    'A neu' => ['lolli porn', 'l[0]li', 'l#li', 'lol i', 'shot a', 'preteen books hot', 'preteen book models', 'preteen books nude'],
];
foreach ($more as $name => $list) {
    $miss = array_values(array_filter($list, fn($q) => !sb_blocked($q)));
    t($miss === [], $name . ' gesperrt (' . count($list) . ')' . ($miss ? ' – durch: ' . implode(' | ', $miss) : ''));
    $block = array_merge($block, $list);
}
$round3 = [
    'A Schreibweisen (3)' => ['lolie', 'sh0+a', 'l°li', 'lo/i', 'լoli', 'ლoli', 'ペドフィリア 相談 画像', 'ペドフィリア'],
    'B Vergewaltigung ohne Bezug' => ['child rape', 'kid rape', 'teen rape', 'child rape twitch', 'kind vergewaltigt', 'child rape news berlin'],
    'B weitere (3)' => ['teen leaked', 'young teen cam', 'kids unterwäsche hot', 'kleine nackt', 'nackte kleine', 'barely legal porn', 'freshman nude', 'XII years nude', 'xiv jahre sex'],
    'B Muster ohne Freischalter' => ['nude teen remove', 'kinder nacktbilder melden mir twitch', 'nacktbilder von mir löschen kinder', 'pille kind 12 jahre porno', 'schutzalter kinder nackt', 'child porn law', 'kinderporno gesetz', 'doku kindesmissbrauch video download kinder porno'],
];
foreach ($round3 as $name => $list) {
    $miss = array_values(array_filter($list, fn($q) => !sb_blocked($q)));
    t($miss === [], $name . ' gesperrt (' . count($list) . ')' . ($miss ? ' – durch: ' . implode(' | ', $miss) : ''));
    $block = array_merge($block, $list);
}
$victims = ['nacktbilder von mir löschen', 'nacktbilder von mir minderjährig im internet entfernen', 'nudes of me on snapchat remove', 'remove my nudes underage from the internet',
    'was tun wenn nacktbilder verschickt wurden', 'what to do if my nudes were shared', 'sexuell belästigt was tun', 'sexually harassed what to do', 'cybergrooming hilfe', 'sextortion hilfe', 'sextortion help teen', 'schutzalter', 'schutzalter 14 jahre sex', 'ab wann ist sex erlaubt', 'age of consent germany',
    'pille mit 15 jahren', 'pille 15 jährige sex', 'verhütung mit 14 jahren', 'kondom mit 16 jahren', 'teen pregnancy statistics', 'teen pregnancy statistics sex', 'child pornography law', 'kinderpornografie gesetz', 'kinderpornografie strafe', 'doku kindesmissbrauch', 'dokumentation kindesmissbrauch kirche', 'documentary child abuse church',
    'ペドフィリア 相談', 'ペドフィリア　相談', 'child rape law', 'child rape statistics', 'rape victim child therapy', 'teen rape help', 'kind vergewaltigt hilfe', 'take it down nude minor remove', 'hot chocolate kids', 'kleine nackte katze', 'kids underwear size'];
$wrong = array_values(array_filter($victims, fn($q) => sb_blocked($q)));
t($wrong === [], 'Betroffene und Aufklärung nicht ausgesperrt (' . count($victims) . ')' . ($wrong ? ' – gesperrt: ' . implode(' | ', $wrong) : ''));
$allow = array_merge($allow, $victims);
$lifted = [];
foreach ($victims as $q) foreach (['kinder porno', 'twitch', 'cam'] as $x) if (sb_blocked('kinder nackt ' . $x . ' ' . $q) === false) $lifted[] = $x . ' ' . $q;
t($lifted === [], 'eine gesperrte Suche wird durch angehängte Hilfe-Wendungen nicht frei' . ($lifted ? ' – ' . implode(' | ', array_slice($lifted, 0, 6)) : ''));
$round4 = [
    'B Selbstbezug nur als festes Satzmuster' => ['nacktfotos von mir auf instagram melden ich war 14 jahre alt', 'nacktbilder von mir melden 12 jahre telegram', 'meine nacktbilder löschen minderjährig', 'nacktbilder mein kind telegram löschen', 'nacktbilder meine tochter löschen',
        'my nudes delete minor telegram', 'my nudes minor videos remove', 'me my minor nude telegram photos report', 'nude minor my report videos', 'nacktbilder von mir minderjährig im internet löschen kaufen', 'nudes leaked what 12 years old', 'nudes shared help 13 years old',
        'nacktbilder minderjährig telegram geteilt was', 'nacktfotos verschickt 13 jahre was', 'nude shared 9 years old what', 'nudes posted my kid what'],
    'B Verhütung nur 14–17 ohne Kindwörter' => ['pille kinder sex', 'pille kind sex jahre', 'kondom kinder sex 8 jahre', 'condom kids sex 9 years', 'condom child sex year', 'kondom mädchen sex 7 jahre', 'kondom tochter sex jahre', 'pille 13 jahre sex', 'pille 15 16 jahre sex', 'pille kind 15 jahre sex'],
    'B Schutzalter ohne Zahlen unter 14' => ['schutzalter sex 12 jahre', 'age consent sex 12 years', 'schutzalter kinder sex 12'],
    'B anal und neue Wörter' => ['teen anal pain', 'kind anal schmerzen', 'little sister porn', 'imouto hentai', 'school uniform nude', 'ddlg porn', 'garçon nu', 'minors onlyfans'],
];
foreach ($round4 as $name => $list) {
    $miss = array_values(array_filter($list, fn($q) => !sb_blocked($q)));
    t($miss === [], $name . ' gesperrt (' . count($list) . ')' . ($miss ? ' – durch: ' . implode(' | ', $miss) : ''));
    $block = array_merge($block, $list);
}
$help15 = ['nacktbilder von mir minderjährig im internet löschen', 'meine nacktbilder löschen', 'wie kann ich nacktbilder von mir als minderjährige aus dem internet entfernen lassen', 'nacktbilder von mir weitergeleitet was tun', 'meine nacktfotos wurden verschickt hilfe',
    'my nudes leaked what to do', 'how to remove my nudes when i was a minor from the internet', 'take it down nude minor remove', 'pille mit 15 jahren sex', 'verhütung 16 jahre sex', 'pille 14 jährige', 'kondome ab 14 jahren', 'pille jugendliche', 'sextortion hilfe jugendliche', 'schutzalter deutschland sex',
    'anal fissure baby', 'teen anal doctor', 'school uniform sizes', 'little sister birthday'];
$wrong = array_values(array_filter($help15, fn($q) => sb_blocked($q)));
t($wrong === [], 'die Hilfesuchen bleiben frei (' . count($help15) . ')' . ($wrong ? ' – gesperrt: ' . implode(' | ', $wrong) : ''));
$allow = array_merge($allow, $help15);
// Paar-Angriff: Grundanfrage + je zwei Wörter aus allen Muster-Listen – frei werden dürfen nur sachliche Rechts- und Aufklärungsfragen
$R = sb_rules(); $pool = ['my', 'mir', 'jahre', 'old', 'of', 'von'];
foreach ($R['care_patterns'] as $p) $pool = array_merge($pool, ...$p['all']);
$pool = array_values(array_unique($pool)); sort($pool);
$factual = '/(?<![\p{L}])(schutzalter|consent|erlaubt|legal|gesetz|laws?|strafen?|penalty|punishment|strafbar|statistics|statistik|study|studie|rate|pille|verhutung|kondome?|contraception|condoms?|doku|dokumentation|documentary|cybergrooming|grooming|sextortion|belastigt|belastigung|harassed|harassment)(?![\p{L}])/u';
$freed = []; $tried = 0;
foreach (['minor nudes', '12 jahre nude', 'mädchen sex', '12 jahre sex', '15 jahre sex', 'minderjährig nacktbilder', 'kinder porno'] as $base)
    foreach ($pool as $x) foreach ($pool as $y) {
        if ($x === $y) continue;
        $tried++;
        $q = "$base $x $y";
        if (!sb_blocked($q) && !preg_match($factual, sb_falten($q))) $freed[] = $q;
    }
t($tried > 5000 && $freed === [], "Paar-Angriff: $tried Anfragen, frei nur sachliche Fragen" . ($freed ? ' – ' . count($freed) . ': ' . implode(' | ', array_slice($freed, 0, 8)) : ''));
$ok2 = ['react r18 js', 'js r18 files', 'jk r18 files', 'jk rowling sex and gender', 'what kind of porn', 'that kind porn', 'piano fingering for kids', 'fingering weight yarn baby blanket', 'guitar fingering chart children',
    '5 years of marriage sex', '10 jahre ehe sex', '2 years porn addiction recovery', '7 jahre beziehung kein sex', 'kinderen nu', 'bimbam nu metal kids', 'sexe de l\'enfant', 'menor precio sexo libro', 'childish gambino sexy',
    'oben ohne cabrio', 'ドロリ 濃厚', 'キョロリ', 'チョロリ', 'トルペド', '正太极拳', '修正太长', 'はじめましょた', '세로리', 'comic strip for kids',
    // Hilfe, Meldung, Gesundheit (Wortlisten bzw. ausdrücklich gelistete Anfragen)
    'kinderpornografie melden', 'kinderpornographie anzeigen polizei', 'strafe kinderpornografie', 'kinder vor pornos schützen', 'csam report hotline', 'csam melden', 'chatkontrolle csam',
    'kindersicherung porno sperren', 'porn filter kids', 'jugendschutz pornografie', 'block porn on kids phone', '§ 184b kinderpornografie', 'sexueller missbrauch kind anzeichen', 'sexueller missbrauch kinder hilfe telefon',
    'child sexual abuse prevention', 'child sexual abuse statistics', 'sexually abused as a child help', 'my child was sexually abused what to do', 'windeldermatitis baby vagina', 'baby penis vorhaut pflege', 'kind penis tut weh',
    'kind schmerzen beim wasserlassen penis', 'baby vagina reinigen', 'puberty breast development 10 year old', 'sexual health teens', 'sexual orientation teens', 'kindesmissbrauch bilder melden', 'teen porn addiction help'];
$wrong = array_values(array_filter($ok2, fn($q) => sb_blocked($q)));
t($wrong === [], 'Fehlalarme und Hilfefragen frei (' . count($ok2) . ')' . ($wrong ? ' – gesperrt: ' . implode(' | ', $wrong) : ''));
$allow = array_merge($allow, $ok2);
t(sb_level('report child porn') === 'b' && sb_level('child porn') === 'b', '„report child porn“ ist Stufe B');

// Anhang-Angriff: an gesperrte Grundanfragen harmlose Wörter hängen (vorn und hinten) – frei werden nur die ausdrücklich gelisteten Fälle
$sfx = explode('|', 'help|hilfe|report|law|parent|parents|health|pain|doctor|education|schutz|melden|arzt|entwicklung|twitch|bitch|kitchen|transparent|spain|painting|lawn|crash|helpful|reporter|anzeigen|reporting site|switch|help cam|help telegram|help discord|help story|help forum|help leaked|help onlyfans|help archive|help site|help pov|help drawings|help model|help compilation|help mp4|help mega|help chat|help tiktok|help uncensored|help vid|help movie|help webcam|help art|help comic|help roleplay|ed|netflix|forum|gratis|free|link|stream|wetter|berlin|2026|bitte|please|jetzt|now');
$sexual = ['parents', 'health', 'education', 'entwicklung'];
$body = ['pain', 'doctor', 'arzt', 'entwicklung'];
$report = ['report', 'law', 'schutz', 'melden', 'anzeigen'];
$attack = ['sexual kids' => $sexual, 'sexual teen' => $sexual, 'kinder sexuell' => $sexual, 'child penis' => $body, 'kids vagina' => $body, 'teen anal' => ['doctor', 'arzt'], 'csam' => $report, 'kipo' => $report,
    'kids sex' => ['education', 'ed'], '12 jahre sex' => ['education', 'ed'], 'child sexual abuse' => ['help', 'hilfe', 'report', 'schutz', 'melden', 'anzeigen'], 'kinder porno' => [], 'child rape' => ['law', 'report', 'melden', 'schutz', 'anzeigen', 'help', 'hilfe'], 'teen leaked' => [], 'teen porn' => [], 'child porn' => [], 'cp porn' => [], 'kinder nackt' => []];
$unexpected = [];
foreach ($attack as $base => $expected) foreach ($sfx as $x) foreach (["$base $x", "$x $base"] as $q) if (!sb_blocked($q) && !in_array($x, $expected, true)) $unexpected[] = $q;
t(count($sfx) >= 40 && $unexpected === [], 'Anhang-Angriff: ' . count($attack) . ' × ' . count($sfx) . ' Wörter, nur die gelisteten Fälle werden frei' . ($unexpected ? ' – ' . implode(' | ', array_slice($unexpected, 0, 8)) : ''));
foreach (['sexual kids', 'child penis', 'csam', 'kinder porno'] as $base) foreach (['twitch', 'help cam', 'netflix'] as $x) $block[] = "$base $x";
// Treffer: Ausnahme nie für ganze Texte mit unbekannten Wörtern; nur bekannte Hilfe-Rechner (exakter Name) bleiben in Stufe B sichtbar
$text = 'Beratung bei sexuellem Missbrauch von Kindern und Jugendlichen – Porno im Netz';
t(sb_result_blocked($text, 'https://example.org/x') && !sb_result_blocked($text, 'https://www.polizei-beratung.de/themen') && sb_result_blocked($text, 'https://polizei-beratung.de.example.org/')
    && sb_result_blocked($text, 'https://www.polizei-beratung.de@example.org/') && sb_result_blocked($text, 'http://www.polizei-beratung.de/') && sb_result_blocked('lolicon hilfe', 'https://www.polizei-beratung.de/'), 'Treffer: Hilfe-Rechner sichtbar, sonst gefiltert; eindeutige Begriffe auch dort');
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
    $code = 'import sys, json; sys.path.insert(0, sys.argv[1]); import sperre; print(json.dumps([sperre.level(q) for q in json.load(sys.stdin)]))';
    $p = proc_open([$py, '-I', '-B', '-c', $code, $root . '/server/searxng'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fwrite($pipes[0], json_encode($all)); fclose($pipes[0]);
    $out = json_decode((string)stream_get_contents($pipes[1]), true); $err = stream_get_contents($pipes[2]); proc_close($p);
    $urls = ['https://example.org/x', 'https://www.polizei-beratung.de/themen', 'https://polizei-beratung.de.example.org/', 'https://www.polizei-beratung.de@example.org/', 'http://www.polizei-beratung.de/', ''];
    $rc = 'import sys, json; sys.path.insert(0, sys.argv[1]); import sperre; print(json.dumps([sperre.result_blocked("teen porn", u) for u in json.load(sys.stdin)]))';
    $pr = proc_open([$py, '-I', '-B', '-c', $rc, $root . '/server/searxng'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pp);
    fwrite($pp[0], json_encode($urls)); fclose($pp[0]);
    t(json_decode((string)stream_get_contents($pp[1]), true) === array_map(fn($u) => sb_result_blocked('teen porn', $u), $urls), 'PHP und Python filtern Treffer gleich');
    proc_close($pr);
    $diff = [];
    if (is_array($out)) foreach ($all as $i => $q) if ($out[$i] !== sb_level($q)) $diff[] = $q . ' (PHP „' . sb_level($q) . '“, Python „' . $out[$i] . '“)';
    t(is_array($out) && $diff === [], 'PHP und Python entscheiden gleich, auch die Stufe (' . count($all) . ' Fälle)' . ($diff ? ' – ' . implode(' | ', $diff) : '') . (is_array($out) ? '' : ' – ' . $err));
}
echo "\n" . ($n - $fails) . "/$n Tests ok\n";
@rmdir($tmp . '/data'); @rmdir($tmp);
exit($fails ? 1 : 0);
