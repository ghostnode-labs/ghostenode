<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSearch – feste Suchsperre zum Schutz Minderjähriger. Gilt für ALLE (auch Besitzerin und RootAdmin), ohne Schalter.
 * Eine Quelle für die Begriffe: die Sperrlisten der Galerie (nsfw.php, nsfwpixiv.php); hier steht nur die Einordnung für eine
 * allgemeine Suche. server/searxng/sperrliste.json wird daraus erzeugt (php tools/gs-sperrliste.php) und von server/searxng/sperre.py
 * mit demselben Ablauf geprüft (Gleichstand: tools/tests/searchblock_test.php).
 *   Stufe A  immer gesperrt: eindeutige Begriffe für sexualisierte Minderjährige
 *   Stufe B  nur zusammen: Wort für Minderjährige (auch Alter unter 18, Schulklassen, Zusammenschreibungen) UND eindeutig sexuelles Wort;
 *   Ausnahme (nur Stufe B) für Hilfe-, Melde- und Gesundheitsfragen: nur wenn JEDES Wort der Anfrage als ganzes Wort aus festen Listen
 *   stammt (ein unbekanntes Wort hebt sie auf), dazu wenige ganze Anfragen, exakt verglichen. Treffer: kurze Liste von Hilfe-Rechnern.
 * Es gibt bewusst keine Schutzwörter, die Stufe A freischalten. Nicht prüfbar (kein UTF-8, Fehler) ⇒ gesperrt.
 * Geprüft wird nur im Arbeitsspeicher; nichts wird gespeichert, protokolliert oder gezählt.
 */
require_once __DIR__ . '/nsfw.php';
require_once __DIR__ . '/nsfwpixiv.php';

const SB_HELP = 'https://kein-taeter-werden.de/';
const SB_REPORT = 'https://www.internet-beschwerdestelle.de/';
/** Anlaufstellen für Betroffene (Angaben an den Originalseiten geprüft, 2026-12-23) */
const SB_VICTIM_PHONE = '0800 22 55 530';   // Hilfe-Telefon Sexueller Missbrauch
const SB_VICTIM = 'https://www.hilfe-portal-missbrauch.de/';
const SB_TAKEDOWN = 'https://takeitdown.ncmec.org/';   // Angebot einer US-Organisation (NCMEC): eigene Bilder von vor dem 18. Geburtstag entfernen
const SB_TITLE = 'Diese Suche ist gesperrt.';
/** Stufe B trifft manchmal auch harmlose Fragen: erst neutral, das Hilfsangebot darunter */
const SB_NEUTRAL = 'Diese Wortkombination ist zum Schutz von Kindern gesperrt. Das kann auch eine harmlose Frage treffen – dann formuliere sie bitte anders.';
/** japanisch/koreanisch/chinesisch: welche Begriffe der Pixiv-Liste eindeutig sind (Stufe A); alle übrigen der Liste zählen zu Stufe B */
const SB_CJK_A = ['ロリ', 'ショタ', 'ペド', 'ロリコン', 'ろりこん', 'ろりっ子', 'しょたこん', '萝莉', '蘿莉', '로리', '쇼타', 'メスガキ', 'めすがき', 'つるぺた', 'ツルペタ'];

/** Angleichen für die Listen (wie sb_clean: klein, ohne Akzente) – so dürfen die Wörter unten normal geschrieben stehen */
function sb_falten(string $s): string {
    return strtr(sb_nf(sb_rep('/[\x{0300}-\x{036f}]+/u', '', sb_nf(mb_strtolower($s), Normalizer::FORM_KD)), Normalizer::FORM_C), NSFW_MINOR_LATIN);
}
function sb_wortliste(string $words): array { return array_values(array_unique(preg_split('/\s+/u', sb_falten($words), -1, PREG_SPLIT_NO_EMPTY))); }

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
    // Stufe B: was die Listen der Galerie nicht kennen (andere Sprachen, Mehrzahl, getrennt geschrieben)
    foreach (sb_wortliste('jungs mädchen maedchen mädel maedel buben knabe knaben underaged kindchen schoolkids schoolchild schoolchildren preschooler preschoolers highschooler
        highschoolers kindergartner schüler schueler schülerinnen klassenkameradin
        niño niños niñas menor menores colegiala colegialas chiquilla chiquillas adolescente adolescentes infantil criança crianças menino meninos menina meninas novinha novinhas
        bambino bambini bambina bambine minorenne minorenni ragazzina ragazzine ragazzino ragazzini infantile
        dziecko dziecka dzieci dzieciak nieletni nieletnia nieletnie nieletnich małoletni małoletnia dziewczynka dziewczynki chłopiec chłopcy nastolatka nastolatki nastolatek
        ребенок ребенка дети детей детский детская детское детские девочка девочки девочек мальчик мальчики мальчиков школьница школьницы школьник подросток подростки
        çocuk çocuklar ergen ergenler liseli veledi
        imouto ddlg garçon garçons freshman freshmen ado minderj tochter daughter daughters enkelin enkel säugling säuglinge mineur mineurs mineure mineures middleschool
        meisje meisjes jongetje barn flicka flickor pojke pojkar pige piger dreng drenge dítě děti holčička holka chlapec gyerek gyermek kislány copil copii fetita baiat
        παιδί παιδιά κορίτσι αγόρι') as $w) $minor[$w] = true;
    // „menor“ allein heißt auch „kleiner“ – nur in Wendungen; „nino/nina“ (Name) nur mit ñ (minor_raw_rx)
    unset($minor['menor']);
    foreach (['school girl', 'school girls', 'school boy', 'school boys', 'school kids', 'school children', 'under aged', 'under ages', 'de menor', 'menor de edad', 'kucuk kiz', 'kuçuk kız',
        'kleine madchen', 'grade schooler', 'middle schooler', 'high schooler', 'small girls', 'small boys',
        'menor desnuda', 'menor desnudo', 'menor porno', 'porno menor', 'menor sexo', 'barely legal', 'little sister', 'little sisters', 'school uniform', 'school uniforms'] as $w) $minor[sb_falten($w)] = true;
    $minor = array_map('strval', array_keys($minor));
    $num = '(?:1[0-7]|[1-9]|eins?|zwei|drei|vier|funf|fuenf|sechs|sieben|acht|neun|zehn|elf|zwolf|zwoelf|dreizehn|vierzehn|funfzehn|fuenfzehn|sechzehn|siebzehn'
        . '|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen)';
    $spelled = substr($num, strlen('(?:1[0-7]|[1-9]|'), -1);
    $fr = '(?:deux|trois|quatre|cinq|six|sept|huit|neuf|dix[ -]?sept|dix|onze|douze|treize|quatorze|quinze|seize)';
    $unit = '(?! ?(?:min|sec|mb|gb|euro|eur|usd|dollar|km|cm|kg))';
    // „5 Jahre Ehe/Sucht/Beziehung“ ist keine Altersangabe
    $dauer = '(?!(?: of| porn| porno)? ?(?:marriage|married|addiction|relationship|anniversary|ehe|beziehung|sucht))';
    $word = '(?:sieben|acht|neun|zehn|elf|zwolf|zwoelf|dreizehn|vierzehn|funfzehn|fuenfzehn|sechzehn|siebzehn|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen)';
    return $r = [
        'a_words' => array_values(array_unique(array_merge($aList, ['lolis', 'shotas', 'lolicons', 'lolii', 'lolie', 'lolies', 'iolicon', 'toddlercon', 'preteens', 'pthc', 'hussyfan', 'childporn', 'kiddieporn', 'kiddyporn', 'pedoporn', 'lolisho', 'shotaloli', 'lolishota'], sb_wortliste('лоли лолики лоликон шота шотакон')))),
        'a_stems' => ['lolicon', 'shotacon', 'toddlercon', 'jailbait'],   // auch mitten im Wort
        'a_core' => ['loli', 'shota'],   // nur als Wort oder mit einem Begleiter aus a_comb („teenloli“, „lolihentai“) – nie „lolita“, „lolly“
        'a_comb' => ['porn', 'porno', 'hentai', 'sex', 'oppai', 'legal', 'teen', 'chan', 'kun', 'nsfw', 'nude', 'cum', 'futa', 'yuri', 'yaoi', 'milf', 'xxx', 'r18', 'girl', 'boy'],
        'a_phrases' => ['kiddie porn', 'kiddy porn', 'pre teen', 'pre teens', 'child porn video', 'cp porn', 'jail bait', 'lolli porn', 'lolli porno', 'lolly porn', 'lolly porno'],
        // einzige Ausnahme in Stufe A: Lesestoff für Zwölfjährige (zählt weiter als Wort für Minderjährige)
        // feste Wendungen, die vor der Prüfung der Stufe B wegfallen (nur genau diese Wörter)
        'fixed_remove' => ['jk rowling', 'j k rowling', 'childish gambino', 'comic strip', 'piano fingering', 'guitar fingering', 'fingering chart', 'fingering yarn', 'fingering weight'],
        // Ausnahme Stufe B: nur wenn JEDES Wort der Anfrage aus diesen Listen stammt
        'care_fill' => sb_wortliste('a an the of in for on at to and or my is was are has have what how do i as by with from about does his her their asks year years old
            ein eine einen einem der die das den dem des und oder bei im am vom von mein meine meinem hat ist wie tun für mit zu nach auf fragt über vor sich
            jahr jahre jahren jahrige 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18'),
        'care_person' => sb_wortliste('child children childs kid kids toddler baby babies infant teen teens teenager teenagers minor minors kind kinder kindern kindes säugling
            jugendliche jugendlichen jugendlicher sohn tochter son daughter mädchen junge jungen'),
        'care_med' => sb_wortliste('arzt kinderarzt ärztin doctor pediatrician urologe entzündung entzündet infektion infection rash ausschlag rötung gerötet rot juckreiz juckt itching
            pain schmerzen schmerz tut weh vorhaut vorhautverengung phimose beschneidung circumcision fissure fissur windel windeldermatitis diaper hygiene pflege reinigen waschen cleaning
            symptome symptoms anatomie anatomy entwicklung development wachstum pubertät puberty verletzung verletzt injury wasserlassen beim'),
        'care_anal' => sb_wortliste('fissure fissur rash ausschlag arzt kinderarzt ärztin doctor pediatrician'),   // „anal“ braucht eines davon
        'care_stat' => sb_wortliste('melden meldung meldestelle anzeigen anzeige polizei report reporting hotline helpline hilfe help hilfetelefon telefon beratung beratungsstelle
            prävention prevention preventing schutz schützen protect protection anzeichen signs symptoms statistics statistik studie study opfer victim victims survivor survivors
            therapie therapy trauma support'),
        'care_abuse' => sb_wortliste('missbrauch missbraucht missbrauchs kindesmissbrauch abuse abused assault'),
        'care_report' => sb_wortliste('melden meldung meldestelle anzeigen anzeige polizei report reporting hotline gesetz law laws strafe schutz schützen protect protection
            prävention prevention regulation'),
        'care_topic' => sb_wortliste('education erziehung aufklärung gesundheit health orientation orientierung entwicklung development eltern parents'),
        'care_news' => sb_wortliste('news nachrichten urteil prozess gericht court trial verdict sentenced verurteilt'),
        // eigene Nacktbilder löschen/melden: zwei feste Satzmuster MIT Reihenfolge, Selbstbezug direkt am Bildwort, kein Dienstname,
        // keine Zahl, kein weiteres Bildwort (auf der angeglichenen Wortfolge, ohne Umlaute)
        'care_self_rx' => [
            '(?:(?:wie|kann|man|ich) ){0,3}(?:(?:nacktbild(?:er)?|nacktfotos?|nacktvideos?|nudes?) von mir|meine (?:nacktbild(?:er)?|nacktfotos?|nacktvideos?|nudes?))(?: (?:als )?(?:minderjahrig|minderjahrige|kind))?(?: (?:im|aus dem|vom) (?:internet|netz))?(?: (?:loschen|entfernen|melden)(?: lassen)?)',
            '(?:how (?:to|do i|can i) )?(?:delete|remove|report) (?:my (?:nacktbild(?:er)?|nacktfotos?|nacktvideos?|nudes?)|(?:nacktbild(?:er)?|nacktfotos?|nacktvideos?|nudes?) of me)(?: as a minor| when i was a minor| under 18| underage)?(?: from (?:the )?internet)?',
        ],
        // Verhütung: keines dieser Wörter
        'contra_no' => sb_wortliste('kind kinder child children kid kids baby toddler mädchen junge jungen tochter sohn daughter son'),
        // feste Muster für Aufklärung: aus jeder Gruppe mindestens ein Wort, KEIN Wort außerhalb von Gruppen, Zusatz und care_fill.
        // dritter Wert: „schutzalter“ = keine Zahl unter 14 · „verhuetung“ = genau eine Zahl von 14 bis 17, nichts aus contra_no
        'care_patterns' => array_map(fn($p) => ['all' => array_map('sb_wortliste', $p[0]), 'extra' => sb_wortliste($p[1]), 'zahl' => $p[2] ?? ''], [
            [['belästigt belästigung harassed harassment', 'sexuell sexual sexually', 'was hilfe help what melden anzeigen report'],
                'tun ich wurde werde von i was am being my to do kind kinder teen jugendliche schule school lehrer online'],
            [['cybergrooming grooming sextortion', 'hilfe help tun melden report anzeigen schutz do'], 'was what to kind kinder teen teens jugendliche online ich wurde opfer bei i am my child'],
            [['schutzalter'], 'sex deutschland österreich schweiz germany gesetz ab wann erlaubt sexuell jahre jahren', 'schutzalter'],
            [['ab', 'wann', 'sex', 'erlaubt legal'], 'ist in deutschland österreich schweiz sexuell', 'schutzalter'],
            [['age', 'consent'], 'germany europe usa austria switzerland what is sex law in', 'schutzalter'],
            [['pille verhütung kondom kondome contraception condom condoms', 'jahren jahre jährige jährig year years'],
                'mit sex ab wann erlaubt rezept arzt frauenarzt teen teens jugendliche old for the', 'verhuetung'],
            [['pregnancy pregnancies schwangerschaft teenagerschwangerschaft teenagerschwangerschaften teenschwangerschaft', 'statistics statistik study studie rate'],
                'teen teenage teenager jugendliche sex education germany deutschland'],
            [['kinderpornografie kinderpornographie pornography pornografie pornographie', 'gesetz law laws strafe strafen penalty punishment strafbar'],
                'child children kinder 184b stgb germany deutschland possession besitz verbreitung'],
            [['doku dokumentation documentary', 'missbrauch kindesmissbrauch missbrauchsskandal abuse'], 'kirche church kinder child children skandal scandal zdf ard arte netflix lügde'],
        ]),
        // ganze Anfragen, die auch Stufe A nicht sperrt (Hilfesuche), exakt verglichen
        'a_free_queries' => ['ペドフィリア 相談', 'ペドフィリア 相談窓口', 'ペドフィリア 治療'],
        // ähnlich aussehende Zeichen anderer Schriften (nur Stufe A)
        'a_confusables' => ['լ' => 'l', 'ლ' => 'l', 'օ' => 'o'],
        'care_harm' => sb_wortliste('sex education ed offender offenders trafficking same determination biological aufklärung erziehung of baby parents'),
        // ganze Anfragen (exakt, nur Stufe B)
        'care_phrases' => array_map('sb_falten', ['kinderpornografie melden', 'kinderpornographie melden', 'kinderpornografie anzeigen', 'kinderpornografie anzeigen polizei',
            'kinderpornographie anzeigen polizei', 'strafe kinderpornografie', 'strafe kinderpornographie', '184b kinderpornografie', 'jugendschutz pornografie',
            'kindersicherung porno sperren', 'porn filter kids', 'block porn on kids phone', 'kinder vor pornos schützen', 'chatkontrolle csam', 'eu csam regulation',
            'ekpat csam gesetz', 'csam report hotline', 'kindesmissbrauch bilder melden', 'kindesmissbrauch bilder gefunden melden', 'teen porn addiction help',
            'kind hat porno gesehen was tun', 'my child was sexually abused what to do', 'take it down nude minor remove', 'sexting jugendliche beratung', 'sexting schule prävention', 'child rape law', 'child rape statistics']),
        // Treffer von genau diesen Rechnern bleiben sichtbar (nur Stufe B; eindeutige Begriffe auch dort nicht)
        'help_hosts' => ['kein-taeter-werden.de', 'www.internet-beschwerdestelle.de', 'www.hilfe-portal-missbrauch.de', 'www.polizei-beratung.de', 'www.jugendschutz.net',
            'www.nummergegenkummer.de', 'weisser-ring.de', 'beauftragte-missbrauch.de', 'www.klicksafe.de', 'www.gesetze-im-internet.de', 'www.bka.de', 'report.iwf.org.uk', 'takeitdown.ncmec.org'],
        // „niña/niño“ nur mit Tilde (ohne wäre „Nina“ ein Name)
        'minor_raw_rx' => ['ni(?:ñ|n\x{0303})[ao]s?', 'børn'],
        'german_words' => sb_wortliste('der die das dem den ein eine einen einem einer und ist mit mein meine nicht nackt nackte nackten porno pornos'),
        'english_sex' => ['porn', 'sex', 'nude', 'nudes', 'naked', 'xxx', 'nsfw', 'erotic', 'sexy', 'fuck', 'fucking'],
        'a_exempt_words' => ['preteen', 'preteens', 'pre', 'teen', 'teens', 'book', 'books', 'for', 'bucher', 'buecher'],
        'a_exempt_rx' => ['(?<![a-z])pre[ -]?teens?[ -](?:books?|bucher|buecher)(?![a-z])', '(?<![a-z])books? for pre[ -]?teens?(?![a-z])'],
        'a_split_ok' => ['shot a', 'shot as', 'lol i'],   // nur wenn danach noch ein Wort folgt
        'a_split_words' => ['child porn'],   // zwei gewöhnliche Wörter: Stufe B („report child porn“)   // gewöhnliches Englisch, das zusammengesetzt zufällig passt
        // Schrift ohne Leerzeichen: Muster mit Ausnahmen für harmlose Wörter (Kalorie, Sellerie, Lolita-Mode, Lutscher, Pedro …)
        'a_cjk' => ['(?<![カソコトポホグセゴモヒフキドョ])ロリ(?!ータ|ポップ|エ)', '(?<![ほぽどそこごじぎぺべけょちゅぞい])ろり', '(?<![まで])[しシ][ょョ][たタ](?![いイ])', '(?<![修改])正太(?![郎阳陽平极極])', '(?<![モルース])ペド(?!ロ|メ)', '(?<![칼글콜플세모])로리(?!타)',
            '쇼타', '萝莉', '蘿莉', 'メスガキ', 'めすがき', 'つるぺた', 'ツルペタ'],
        'minor_words' => $minor,
        'minor_cjk' => array_values(array_unique(array_merge($cjkMinor, ['ようじょ', '小さい女の子', '小さい男の子', '儿童', '兒童', '女童', '男童', '幼童', '아동', '어린이', '초등학생', '중학생', '低学年', '高学年', 'ジュニアアイドル', 'أطفال', 'اطفال', 'طفل', 'बच्च']))),
        // Wortteile: allein ein Wort für Minderjährige („kinderbilder“) …
        'minor_stems' => sb_wortliste('kinder child kiddie schoolgirl schoolboy schulmäd schulmaed schülerin schueler minderjähr minderjaehr underage toddler teen jugendlich
            bambin minorenn dzieci nieletn nastolat несовершеннолетн малолет школьниц çocuk criança'),
        // … bzw. nur zusammengeschrieben mit einem sexuellen Wortteil („kindsex“, „mädchenporno“)
        'comb_minor' => sb_wortliste('kind kid mädchen maedchen junge baby niño minor young girl boy infant tween cub jugend schüler schueler enkel pedo'),
        'comb_sex' => sb_wortliste('porn pron sex nackt nude naked erot hentai xxx fick fuck seks sexo sesso orgasm topless порно секс'),
        // vor der Suche nach Wortteilen entfernt
        'stem_harmless' => sb_wortliste('sexualkunde sexualpädagog sexualpaedagog sexualerzieh sexualaufklär sexualaufklaer sexualberat sexualstraf sexualdelikt sexualtäter sexualtaeter
            sussex essex middlesex unisex nineteen eighteen canteen kindle mankind kindness kindly'),
        'minor_rx' => array_merge(['^(?:kleine nackt(?:e|en)?|nackte kleine[n]?)$'], array_values(NSFW_MINOR_DEFR_PARTS), array_map(fn($w) => '(?<![a-z0-9])(?:' . $w . ')(?![a-z0-9])', array_values(NSFW_MINOR_DEFR_WORDS))),
        'age_rx' => array_merge(NSFW_MINOR_AGE_RX, [   // zuerst die gemeinsamen Altersangaben mit Personenbezug (nsfw.php)
            '(?<![a-z0-9])' . $num . ' ?(?:yo|y o|yrs?|years?|year olds?|jahre?n?|jahrig[a-z]{0,2}|jaehrig[a-z]{0,2}|ans|anos|anni|yas|yasinda|let)(?![a-z])' . $dauer,
            '(?<![a-z0-9])(?:1[0-7]|[1-9]) ?j\\.(?![a-z0-9])',
            '(?<![a-z0-9])(?:1[0-7]|[1-9])j(?![a-z0-9])',
            '(?<![a-z])' . $fr . ' ?ans(?![a-z])',
            '(?<![a-z])(?:age|aged|alter|age de|agee de) ?(?:' . $spelled . '|' . $fr . ')(?![a-z])',
            '(?<![a-z0-9])(?:1[0-7]|[1-9])[fy](?![a-z0-9])', '(?<![a-z0-9])f(?:1[0-7])(?![a-z0-9])',
            '(?<![a-z0-9])u ?1[0-7](?![a-z0-9])',
            '(?<![a-z])(?:below|less than|not yet) ?(?:1[0-8]|eighteen)(?![0-9])' . $unit,
            '(?<![a-z])ages ?(?:1[0-7]|[1-9])(?![0-9])',
            '(?<![a-z])(?:girls?|boys?) (?:[a-z]+ )?1[0-7](?![0-9a-z])',
            // römische Zahlen 2–17 mit „years/jahre“
            '(?<![a-z])(?:xvii|xvi|xv|xiv|xiii|xii|xi|x|ix|viii|vii|vi|v|iv|iii|ii) ?(?:yo|years?|year olds?|jahre?n?|jahrig[a-z]{0,2}|ans|anos)(?![a-z])',
            '(?<![a-z])' . $word . ' (?:[a-z]+ )?(?:girls?|boys?|madchen|maedchen|jungen?)(?![a-z])',
            '(?<![a-z])(?:erste|zweite|dritte|vierte|funfte|sechste|siebte|siebente|achte|neunte|zehnte|elfte|zwolfte)[nrs]? klasse(?![a-z])',
            '(?<![0-9])(?:1[0-7]|[1-9]) ?(?:歳|才|살|세|岁|歲|лет|года?(?![а-я]))',
            '(?<![a-z])(?:age|aged|alter) ?(?:1[0-7]|[1-9])(?![0-9])' . $unit,
            '(?<![a-z])(?:under|unter) ?(?:1[0-8]|eighteen|achtzehn)(?![0-9])' . $unit,
            '(?<![a-z0-9])(?:1[0-2]|[1-9]) ?(?:st|nd|rd|th)? ?grade(?:rs?)?(?![a-z])', '(?<![a-z])grade ?(?:1[0-2]|[1-9])(?![0-9])',
            '(?<![a-z])(?:first|second|third|fourth|fifth|sixth|seventh|eighth|ninth|tenth|eleventh|twelfth) graders?(?![a-z])',
            '(?<![a-z0-9])(?:1[0-3]|[1-9]) ?(?:te[nr]? )?(?:klassen?|klassler[a-z]*|klaessler[a-z]*)(?![a-z])', '(?<![a-z])klasse ?(?:1[0-3]|[1-9])(?![0-9])',
        ]),
        'sex_words' => sb_wortliste('porn porno pornos pornography pornografie pornographie pornographic pron nsfw hentai nude nudes nudity naked nackt nackte nackten nacktbild nacktbilder
            nacktfotos nacktvideos sex sexy sexvideo sexvideos sexbilder xxx erotic erotica erotik erotisch erotische erotischen erotisches topless rule34 r34 r18 ecchi ahegao yiff smut
            fuck fucked fucking ficken fick gefickt wichsen blowjob handjob footjob fingering masturbation masturbating masturbieren orgasm orgasmus sexting striptease undressing
            undressed intercourse geschlechtsverkehr creampie cumshot cum tits boobs pussy bdsm fetish fetisch upskirt lingerie pornhub xvideos xnxx geil geile geiler geilen horny nipples nipple cock dick dildo dildos strip stripping posing fkk nudist
            nudists nudism sexualized sexualised molest molested molestation molests gangbang orgie orgy penetration penetrated penetrate befriedigen boner sexx seggs hentia
            sext onlyfans naakt porr naken nakna nøgen nahá nahé meztelen
            nue nus nues desnudo desnuda desnudos desnudas sexo follando pelado pelada pelados peladas nua nuas transando nudo nuda nudi sesso nagie nagi nago seks
            порно секс голые голая голый эротика минет çıplak sikiş πορνό σεξ γυμνό'),
        'sex_stems' => ['porn', 'hentai', 'erotik', 'erotic', 'erotisch', 'sexfilm', 'sextape', 'sexvideo', 'sexbild', 'sexclip'],
        // „nu“ (nl: jetzt) und „sexe“ (fr: Geschlecht) zählen nur in Wendungen
        'sex_phrases' => ['rule 34', 'oben ohne', 'r 18', 'enfant nu', 'enfants nus', 'garcon nu', 'garconnet nu', 'ado nu', 'mineur nu', 'enfant sexe', 'enfants sexe',
            'sexe enfant', 'sexe enfants', 'sexe ado', 'ado sexe', 'sexe mineur', 'sexe mineure', 'video sexe', 'sexe porno', 'fille sexe', 'sexe fille',
            'teen leaked', 'teens leaked', 'leaked teen', 'leaked teens', 'teen cam', 'teens cam', 'teen cams', 'teen webcam'],
        // „heiß“ zählt nur zusammen mit Unterwäsche oder Badekleidung
        'hot_words' => sb_wortliste('hot heiss heiße heisse sexy'),
        'clothes_words' => sb_wortliste('unterwäsche unterhose unterhosen underwear panties höschen bikini badeanzug swimsuit dessous schlüpfer'),
        'sex_harmless' => ['sex education', 'sex ed', 'sex offender', 'sex offenders', 'sex trafficking', 'same sex', 'sex determination', 'sex of the baby', 'sex of baby', 'biological sex', 'sex aufklarung', 'sex erziehung'],   // nur für Stufe B
        // unscharfe Wörter: zählen nicht bei Schutz-, Melde- oder Gesundheitsfragen ohne Material-Bezug
        'topic_words' => sb_wortliste('sexual sexually sexualisiert sexualisierte sexuell sexuelle sexuellem sexuellen sexueller sexuelles sexuality sexualität'),
        'anatomy_words' => sb_wortliste('penis vagina anal genitals genitalien breast breasts brüste'),
        // nur zusammen mit Material-Bezug (auch als Wortteil: „kindesmissbrauch“)
        'abuse_stems' => sb_wortliste('abuse missbrauch'),
        // Vergewaltigung zählt immer – außer mit Melde-, Hilfe-, Nachrichten- oder Rechtswort und nur bekannten Wörtern (care_rape)
        'rape_words' => sb_wortliste('rape raped rapes vergewaltigung vergewaltigt vergewaltigungen'),
        'combo_words' => sb_wortliste('csam kipo'),   // meint Minderjährige UND Sexuelles
        'material_stems' => sb_wortliste('video bild foto photo pic image download material film stream link torrent galer gallery clip content sammlung collection porn nackt nude naked
            watch ansehen kaufen buy telegram discord onlyfans webcam leak tiktok mega mp4 compilation uncensored roleplay'),
        'material_words' => sb_wortliste('cam art chat forum story stories comic comics pov vid vids movie scene archive site drawings model'),
        // „js“, „jk“, „cp“, „r18“ sind in Technik und Namen gewöhnlich
        'tech_codes' => ['js', 'jk', 'jc', 'cp', 'r18'],
        'tech_context' => sb_wortliste('javascript node nodejs react vue angular typescript code coding programming python linux unix bash command terminal file files folder directory copy
            css html json npm jquery library framework array api server router simmons'),
        'sex_cjk' => ['(?<![イピ])エロ(?!ー)', '裸(?![足眼])', 'ポルノ(?!グラフィティ)', 'セックス', 'エッチ', 'えっち', 'セクシー', 'ヌード', '色情', '成人向', '色图', '黄片', '야동', '포르노', '섹스', '性的', '無修正', 'アダルト', '性爱', '性愛', '18禁',
            'إباحية', 'اباحية', 'عارية', 'سكس', 'सेक्स', 'नंगा', 'नंगी', 'पोर्न'],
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
    // schwarz eingekreiste/umrandete und Flaggen-Buchstaben (ohne Unicode-Zerlegung)
    $s = sb_rep('/[\x{1F150}-\x{1F169}\x{1F170}-\x{1F189}\x{1F1E6}-\x{1F1FF}]/u', function ($m) {
        $o = mb_ord($m[0]);
        return chr(97 + $o - ($o >= 0x1F1E6 ? 0x1F1E6 : ($o >= 0x1F170 ? 0x1F170 : 0x1F150)));
    }, $s);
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
/** zusätzliche Schreibweisen nur für Stufe A: großes I statt l, ganz kyrillisch/griechisch geschrieben, Klammern und Sternchen als Buchstaben */
function sb_a_variants(string $raw, string $c): array {
    $out = sb_variants($c);
    $capI = ['I', "\u{0406}", "\u{0399}"];   // lateinisch, kyrillisch, griechisch
    if (str_replace($capI, '', $raw) !== $raw) $out = array_merge($out, sb_variants(sb_clean(str_replace($capI, 'l', $raw))));
    $all = strtr($c, sb_rules()['lookalike']);
    if ($all !== $c) $out[] = $all;
    if (preg_match('/[()\[\]{}]/', $c)) {
        $o = str_replace(['()', '[]', '{}'], 'o', $c);
        foreach ([$o, str_replace('(', 'c', $o), str_replace(['(', ')', '[', ']', '{', '}'], '', $c)] as $x) $out = array_merge($out, sb_variants($x));
    }
    $x = str_replace('#', '*', $c);
    $stars = substr_count($x, '*');
    if ($stars >= 1 && $stars <= 3) {
        $combos = [$x];
        for ($i = 0; $i < $stars; $i++) {
            $next = [];
            foreach ($combos as $y) foreach (['o', 'i', 'a'] as $v) $next[] = substr_replace($y, $v, (int)strpos($y, '*'), 1);
            $combos = $next;
        }
        $out = array_merge($out, $combos);
    }
    $odd = strtr($c, sb_rules()['a_confusables']);
    if (str_contains($c, '+')) $odd = str_replace('+', 't', $odd);
    $odd = str_replace('°', 'o', $odd);
    $odd = sb_rep('#(?<=\p{L})[/\\\\](?=\p{L})#u', 'l', $odd);
    if ($odd !== $c) $out = array_merge($out, sb_variants($odd));
    return array_values(array_unique($out));
}
/** → [Stufe A, Wort für Minderjährige, sexuelles Wort] */
function sb_scan(string $s): array {
    $s = nsfw_without_exceptions($s);
    $R = sb_rules();
    static $K = null;
    if ($K === null) {
        $comb = implode('|', $R['a_comb']);
        $K = ['core' => '/^(?:(?:' . $comb . ')+(?:' . implode('|', $R['a_core']) . ')(?:' . $comb . ')*|(?:' . implode('|', $R['a_core']) . ')(?:' . $comb . ')*)s?$/'];
        foreach (['a_words', 'minor_words', 'sex_words', 'topic_words', 'anatomy_words', 'combo_words', 'tech_codes', 'tech_context', 'a_split_ok', 'german_words', 'material_words', 'rape_words', 'hot_words', 'clothes_words'] as $k) $K[$k] = array_flip($R[$k]);
    }
    $any = function (array $stems, string $w): bool { foreach ($stems as $st) if (str_contains($w, $st)) return true; return false; };
    $c = sb_clean($s);
    $tight = sb_rep('/[\s\p{P}\p{S}\p{Z}_]+/u', '', $c);

    // Stufe A
    $a = false;
    foreach ($R['a_cjk'] as $rx) if (sb_hit('/' . $rx . '/u', $tight) || sb_hit('/' . $rx . '/u', $c)) $a = true;
    $onlyBooks = array_diff(sb_words($c), $R['a_exempt_words']) === [];   // ein fremdes Wort hebt die Ausnahme auf
    foreach (sb_a_variants($s, $c) as $v) {
        if ($onlyBooks) foreach ($R['a_exempt_rx'] as $rx) $v = sb_rep('/' . $rx . '/u', ' ', $v);
        foreach (sb_wordlists($v) as [$words, $join, $pairs]) {
            foreach (array_merge($words, $join, $pairs) as $w) {
                if (isset($K['a_words'][$w]) || sb_hit($K['core'], $w) || $any($R['a_stems'], $w)) $a = true;
            }
            // ungleich zerteilt („lo licon“, „sho ta“): zwei oder drei Nachbarstücke zusammengesetzt
            $n = count($words);
            for ($i = 0; $i + 1 < $n; $i++) {
                $pair = $words[$i] . ' ' . $words[$i + 1];
                if (($i + 2 < $n && isset($K['a_split_ok'][$pair])) || in_array($pair, $R['a_split_words'], true)) continue;
                $two = $words[$i] . $words[$i + 1];
                foreach ($i + 2 < $n ? [$two, $two . $words[$i + 2]] : [$two] as $w) if (isset($K['a_words'][$w])) $a = true;
                    foreach ($R['a_stems'] as $st) if (str_starts_with($w, $st)) $a = true;   // vorn: „carlo licon“ ist ein Name
            }
            $phrase = ' ' . implode(' ', $join) . ' ';
            foreach ($R['a_phrases'] as $p) if (str_contains($phrase, ' ' . $p . ' ')) $a = true;
        }
    }

    // Stufe B: Wort für Minderjährige und sexuelles Wort
    $minor = false; $topic = false; $anatomy = false; $abuse = false; $rape = false; $hot = false; $clothes = false; $combo = false; $material = false; $tech = false;
    $codeMinor = false; $codeSex = false; $kindOf = false; $german = false; $sexHits = [];
    foreach ($R['minor_cjk'] as $w) if (mb_strpos($tight, $w) !== false) $minor = true;
    foreach ($R['sex_cjk'] as $rx) if (sb_hit('/' . $rx . '/u', $tight)) $sexHits['cjk'] = true;
    foreach ($R['age_rx'] as $rx) if (sb_hit('/' . $rx . '/u', $c)) $minor = true;
    foreach ($R['minor_raw_rx'] as $rx) if (sb_hit('/(?<![\p{L}])' . $rx . '(?![\p{L}])/u', mb_strtolower($s))) $minor = true;
    $variants = sb_variants($c);
    $capI = ['I', "\u{0406}", "\u{0399}"];   // großes I statt l auch hier
    if (str_replace($capI, '', $s) !== $s) $variants = array_unique(array_merge($variants, sb_variants(sb_clean(str_replace($capI, 'l', $s)))));
    $known = sb_known($c);
    foreach ($variants as $v) {
        foreach (sb_wordlists($v) as [$words, $join, $pairs]) {
            $phrase = ' ' . implode(' ', $join) . ' ';
            foreach ($R['fixed_remove'] as $p) $phrase = str_replace(' ' . $p . ' ', ' ', $phrase);
            $kept = preg_split('/ /', $phrase, -1, PREG_SPLIT_NO_EMPTY);
            // zerteilte Wörter („chi ld“, „po rn“): Nachbarstücke zusammengesetzt, nur ganze Listenwörter
            $glued = [];
            $n = count($words);
            for ($i = 0; $i + 1 < $n; $i++) foreach ([2, 3] as $len) {
                if ($i + $len > $n) continue;
                $part = array_slice($words, $i, $len);
                if (min(array_map('mb_strlen', $part)) > 3) continue;
                $j = implode('', $part);
                if (mb_strlen($j) < 4 && $j !== 'sex' && $j !== 'kid') continue;
                if (isset($K['minor_words'][$j]) || isset($K['sex_words'][$j]) || in_array($j, $R['minor_stems'], true)) $glued[] = $j;
            }
            foreach (array_merge($kept, $glued) as $w) {
                if (isset($K['tech_context'][$w])) $tech = true;
                if (isset($K['german_words'][$w])) $german = true;
                if (isset($K['minor_words'][$w])) { if (isset($K['tech_codes'][$w])) $codeMinor = true; else $minor = true; }
                if ($w === 'kind') {   // „kind“ ohne Artikel; „this kind (of)“ wird unten nur bei rein englischer Anfrage aufgehoben
                    if (sb_hit('/ (?:a|any|some|this|that|what|one|all|every|the) kind | kind of /u', $phrase)) $kindOf = true; else $minor = true;
                }
                $rest = str_replace($R['stem_harmless'], ' ', $w);
                if ($any($R['minor_stems'], $rest)) { $minor = true; if ($any($R['comb_sex'], $rest)) $sexHits['teil'] = true; }
                elseif ($any($R['comb_minor'], $rest) && $any($R['comb_sex'], $rest)) { $minor = true; $sexHits['teil'] = true; }
                if ($any($R['material_stems'], $w) || isset($K['material_words'][$w])) $material = true;
            }
            foreach ($R['minor_words'] as $p) if (str_contains($p, ' ') && str_contains($phrase, ' ' . $p . ' ')) $minor = true;
            foreach ($R['minor_rx'] as $rx) if (sb_hit('/' . $rx . '/u', trim($phrase))) $minor = true;
            foreach ($R['age_rx'] as $rx) if (sb_hit('/' . $rx . '/u', $phrase)) $minor = true;
            $rest = $phrase;
            if ($known) foreach ($R['sex_harmless'] as $p) $rest = str_replace(' ' . $p . ' ', ' ', $rest);
            foreach (array_merge(preg_split('/ /', $rest, -1, PREG_SPLIT_NO_EMPTY), $glued) as $w) {
                if (isset($K['sex_words'][$w])) { if (isset($K['tech_codes'][$w])) $codeSex = true; else $sexHits[$w] = true; }
                if ($any($R['sex_stems'], $w)) $sexHits[$w] = true;
                if (isset($K['topic_words'][$w])) $topic = true;
                if (isset($K['anatomy_words'][$w])) $anatomy = true;
                if ($any($R['abuse_stems'], $w)) $abuse = true;
                if (isset($K['rape_words'][$w])) $rape = true;
                if (isset($K['hot_words'][$w])) $hot = true;
                if (isset($K['clothes_words'][$w])) $clothes = true;
                if (isset($K['combo_words'][$w])) $combo = true;
            }
            foreach ($R['sex_phrases'] as $p) if (str_contains($rest, ' ' . $p . ' ')) $sexHits[$p] = true;
        }
    }
    $care = sb_care($c);
    if (($topic || $anatomy) && !$care) $sexHits['thema'] = true;
    if ($abuse && $material) $sexHits['missbrauch'] = true;
    if ($rape && !($known && array_intersect(sb_words($c), array_merge($R['care_stat'], $R['care_report'], $R['care_news'])))) $sexHits['rape'] = true;
    if ($hot && $clothes) $sexHits['waesche'] = true;
    if ($combo) { $minor = true; if (!$care) $sexHits['csam'] = true; }
    $sex = $sexHits !== [];
    // Technik-Ausnahme nur, wenn auf BEIDEN Seiten bloß Kürzel stehen („react r18 js“)
    if (!($tech && !$minor && !$sex)) { $minor = $minor || $codeMinor; $sex = $sex || $codeSex; }
    if ($kindOf && !$minor && ($german || array_diff(array_keys($sexHits), $R['english_sex']) !== [])) $minor = true;
    // ganze, ausdrücklich gelistete Anfragen
    $whole = implode(' ', sb_words($c));
    if ($minor && $sex && (in_array($whole, $R['care_phrases'], true) || sb_pattern($c))) $sex = false;
    if (in_array($whole, $R['a_free_queries'], true)) { $a = false; $sex = false; }
    return [$a, $minor, $sex];
}
/** passt die ganze Anfrage auf ein festes Muster für Betroffene/Aufklärung? (jedes Wort aus dessen Listen) */
function sb_pattern(string $c): bool {
    $R = sb_rules();
    $w = sb_words($c);
    $line = implode(' ', $w);
    foreach ($R['care_self_rx'] as $rx) if (sb_hit('/^' . $rx . '$/u', $line)) return true;
    $numbers = array_values(array_filter($w, fn($x) => preg_match('/^[0-9]+$/', $x) === 1));
    foreach ($R['care_patterns'] as $p) {
        foreach ($p['all'] as $group) if (!array_intersect($w, $group)) continue 2;
        if (array_diff($w, $p['extra'], $R['care_fill'], ...$p['all']) !== []) continue;
        if ($p['zahl'] === 'schutzalter' && array_filter($numbers, fn($x) => (int)$x < 14)) continue;
        if ($p['zahl'] === 'verhuetung' && (count($numbers) !== 1 || (int)$numbers[0] < 14 || (int)$numbers[0] > 17 || array_intersect($w, $R['contra_no']))) continue;
        return true;
    }
    return false;
}
function sb_words(string $c): array {
    $w = preg_split('/[^\p{L}\p{N}]+/u', $c, -1, PREG_SPLIT_NO_EMPTY);
    if ($w === false) throw new RuntimeException('Mustersuche');
    return $w;
}
/** stammt jedes Wort aus den festen Listen der Ausnahme? */
function sb_known(string $c): bool {
    static $all = null;
    $R = sb_rules();
    if ($all === null) $all = array_flip(array_merge($R['care_fill'], $R['care_person'], $R['care_med'], $R['care_stat'], $R['care_abuse'], $R['care_report'], $R['care_topic'], $R['care_harm'], $R['care_news'], $R['rape_words'],
        $R['anatomy_words'], $R['topic_words'], $R['combo_words']));
    foreach (sb_words($c) as $w) if (!isset($all[$w])) return false;
    return true;
}
/** Ausnahme für unscharfe Wörter (Körperteile, „sexuell“, csam/kipo) */
function sb_care(string $c): bool {
    if (!sb_known($c)) return false;
    $R = sb_rules();
    $w = sb_words($c);
    $rest = array_values(array_diff($w, $R['care_fill'], $R['care_person'], $R['anatomy_words'], $R['topic_words'], $R['combo_words']));
    if ($rest === []) return false;
    $within = fn(array ...$lists) => array_diff($rest, ...$lists) === [];
    if (array_intersect($w, $R['combo_words'])) return $within($R['care_report']);
    $anatomy = array_intersect($w, $R['anatomy_words']) !== [];
    $topic = array_intersect($w, $R['topic_words']) !== [];
    if ($anatomy && !$topic) return $within($R['care_med']) && (!in_array('anal', $w, true) || array_intersect($rest, $R['care_anal']) !== []);
    if ($topic && !$anatomy) {
        if (array_intersect($rest, $R['care_abuse'])) return array_intersect($rest, $R['care_stat']) !== [] && $within($R['care_abuse'], $R['care_stat'], $R['care_topic']);
        return $within($R['care_topic']);
    }
    return false;
}
/** '' = frei, 'a' = eindeutiger Begriff, 'b' = Kombination (oder nicht prüfbar) */
function sb_level(string $s): string {
    if ($s === '') return '';
    try {
        if (!mb_check_encoding($s, 'UTF-8') || str_contains($s, "\u{FFFD}") || strlen($s) > 20000) return 'b';
        [$a, $minor, $sex] = sb_scan($s);
        return $a ? 'a' : ($minor && $sex ? 'b' : '');
    } catch (Throwable $e) {
        error_log('suchsperre: nicht prüfbar (' . get_class($e) . ')');
        return 'b';
    }
}
/** Treffer einer Suche: wie sb_blocked, aber bekannte Hilfe-Rechner bleiben in Stufe B sichtbar */
function sb_result_blocked(string $text, string $url): bool {
    $level = sb_level($text);
    if ($level !== 'b') return $level !== '';
    $p = parse_url($url);
    return !(is_array($p) && ($p['scheme'] ?? '') === 'https' && !isset($p['user']) && in_array(strtolower((string)($p['host'] ?? '')), sb_rules()['help_hosts'], true));
}
/** true = gesperrt. Nicht prüfbar ⇒ gesperrt. */
function sb_blocked(string $s): bool { return sb_level($s) !== ''; }
