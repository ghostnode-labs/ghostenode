<?php
/**
 * Bilder-APIs (SFW & NSFW): e621/e926, Danbooru, Gelbooru, Rule34, Yande.re, Konachan, waifu.im, waifu.pics.
 * 9.6: Iwara (MMD-/3D-Videos) – keine offizielle API; genutzt wird nur die öffentliche JSON-Liste, die auch die Webseite iwara.tv
 *      selbst lädt (api.iwara.tv/videos, ohne Anmeldung). Aufbau der Antwort per Abfrage vom eigenen Server ermittelt (2026-12-01),
 *      kein fremder Code. Nur Vorschaubild + Link: abgespielt wird auf iwara.tv, Videos werden nie geladen oder weitergegeben.
 * 9.7: Reddit über die GhostSocial API (Arctic Shift = Grauzone) – nur Besitzerin, nur Vorschaubild + Link (inc/modules/nsfwreddit.php).
 * 9.8: GhostSocial-API-Quellen Reddit, RedGIFs (inc/modules/nsfwredgifs.php) und X über FxTwitter (inc/modules/nsfwx.php) mit Freigabe je Quelle
 *      (aus | besitzerin | alle, inc/modules/nsfwsocial.php); GIFs/Videos werden direkt vom Anbieter im Browser abgespielt.
 * Alles wird auf ein gemeinsames Format gebracht. Eine feste Sperrliste (Darstellungen Minderjähriger) wird
 * IMMER angewendet – in der Suche selbst (soweit die Seite es erlaubt) und zusätzlich beim Filtern der Ergebnisse.
 * Wird von nsfw.php (Galerie), discord.php (Slash-Befehle, Auto-Posts) genutzt.
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';

final class NsfwError extends RuntimeException {}

/** Anbieter => [Name, Icon, Basis-URL, Format, kann NSFW, kann SFW, Hinweis, Seiten-URL für Beiträge] */
const NSFW_PROVIDERS = [
    'e621'      => ['e621', '🦊', 'https://e621.net', 'e621', true, true, 'Furry-Kunst – die größte Furry-Datenbank', 'https://e621.net/posts/'],
    'e926'      => ['e926 (jugendfrei)', '🐾', 'https://e926.net', 'e621', false, true, 'Wie e621, aber nur sichere Bilder', 'https://e926.net/posts/'],
    'danbooru'  => ['Danbooru', '🎨', 'https://danbooru.donmai.us', 'danbooru', true, true, 'Anime-Kunst; ohne Konto max. 2 Tags pro Suche', 'https://danbooru.donmai.us/posts/'],
    'gelbooru'  => ['Gelbooru', '📚', 'https://gelbooru.com', 'gelbooru', true, true, 'Anime-Kunst; braucht API-Schlüssel (Konto → Einstellungen)', 'https://gelbooru.com/index.php?page=post&s=view&id='],
    'rule34'    => ['Rule34', '🔞', 'https://api.rule34.xxx', 'gelbooru', true, false, 'Rule 34; braucht API-Schlüssel (Konto → Optionen)', 'https://rule34.xxx/index.php?page=post&s=view&id='],
    'yandere'   => ['Yande.re', '🌸', 'https://yande.re', 'moebooru', true, true, 'Hochauflösende Anime-Scans', 'https://yande.re/post/show/'],
    'konachan'  => ['Konachan', '🌌', 'https://konachan.com', 'moebooru', true, true, 'Anime-Wallpaper', 'https://konachan.com/post/show/'],
    'konachannet' => ['Konachan.net', '🌌', 'https://konachan.net', 'moebooru', false, true, 'Anime-Wallpaper (jugendfreie Variante von Konachan)', 'https://konachan.net/post/show/'],   // Medien (SFW)
    'waifuim'   => ['waifu.im', '💮', 'https://api.waifu.im', 'waifuim', true, true, 'Zufallsbilder nach Kategorie', ''],
    'waifupics' => ['waifu.pics', '💕', 'https://api.waifu.pics', 'waifupics', true, true, 'Zufallsbilder & Reaktions-GIFs nach Kategorie', ''],
    'iwara'     => ['Iwara (Videos)', '🎞️', 'https://api.iwara.tv', 'iwara', true, true, 'MMD-/3D-Videos; Suche über Tags (z. B. mmd dance), abgespielt wird auf iwara.tv', 'https://www.iwara.tv/video/'],
    'reddit'    => ['Reddit', '👽', 'https://www.reddit.com', 'reddit', true, true, 'Deine Subreddits über die GhostSocial API (Arctic Shift – Grauzone); Bilder, Galerien, GIFs und Videos direkt von Reddit', 'https://www.reddit.com/'],
    'redgifs'   => ['RedGIFs', '🎬', 'https://api.redgifs.com', 'redgifs', true, false, 'Kurzvideos, GIFs und Bilder über die GhostSocial API (offizielle API); Suche, Tags, @Ersteller oder RedGIFs-Adresse', 'https://www.redgifs.com/watch/'],
    'x'         => ['X', '𝕏', 'https://x.com', 'x', true, true, 'Deine X-Konten über die GhostSocial API (FxTwitter – Grauzone); Fotos und Videos direkt von X', 'https://x.com/'],
    'pixiv'     => ['Pixiv', '🅿', 'https://www.pixiv.net', 'pixiv', true, true, 'Pixiv über die GhostSocial API mit deinem Pixiv-Login (Grauzone – nur du); Schlagwörter, leer = Rangliste, @Nutzer-Nr. oder Pixiv-Adresse', 'https://www.pixiv.net/artworks/'],
    'bluesky'   => ['GhostSky 18+', 'B', 'https://bsky.app', 'bluesky', true, false, 'Inhalte von Bluesky (US-Anbieter, CLOUD Act), nur ansehen; #Hashtags, @handle, freier Text oder leer = deine Liste', 'https://bsky.app/'],
];
/** Quellen über die GhostSocial API: nie für den Bot, nie nach Discord, keine gespeicherten Suchen (inc/modules/nsfwsocial.php) */
const NSFW_SOCIAL_SOURCES = ['reddit', 'redgifs', 'x', 'pixiv', 'bluesky'];   // pixiv: nur Besitzerin; bluesky (GhostSky 18+): Besitzerin oder Einzelrecht (nsfwbluesky.php)
const IWARA_THUMB_BASE = 'https://i.iwara.tv/image/thumbnail/';

/** Kategorien der Zufalls-APIs (statt Tags) */
const NSFW_CATEGORIES = [
    'waifuim'   => ['sfw' => ['waifu', 'maid', 'uniform', 'selfies', 'marin-kitagawa', 'raiden-shogun', 'mori-calliope', 'oppai'],
                    'nsfw' => ['ero', 'hentai', 'ecchi', 'ass', 'oppai', 'milf', 'oral', 'paizuri']],
    'waifupics' => ['sfw' => ['waifu', 'neko', 'shinobu', 'megumin', 'hug', 'cuddle', 'pat', 'kiss', 'lick', 'bonk', 'blush', 'smile', 'wave', 'highfive', 'happy', 'wink', 'dance', 'awoo', 'smug', 'nom', 'poke', 'slap', 'cry', 'cringe'],
                    'nsfw' => ['waifu', 'neko', 'trap', 'blowjob']],
];

/**
 * Feste Sperrliste – nicht abschaltbar. Diese Tags kennzeichnen auf den Booru-Seiten Darstellungen Minderjähriger
 * bzw. kindlich wirkender Figuren. Beiträge mit einem davon werden nie angezeigt oder gepostet; Suchen danach sind gesperrt.
 */
const NSFW_FORCED_BLACKLIST = ['young', 'cub', 'loli', 'lolicon', 'shota', 'shotacon', 'child', 'children', 'kid', 'kids', 'toddler', 'baby', 'infant',
                               'underage', 'preteen', 'minor', 'female_child', 'male_child', 'aged_down', 'age_regression', 'young_(lore)', 'child_(lore)',
                               'student_(young)', 'elementary_school', 'middle_school', 'jailbait', 'cp',
                               'teen', 'teens', 'teenager', 'schoolgirl'];   // 9.7: RedGIFs u. a. führen „Teen“ als Tag – im Zweifel sperren (Besitzerin-Regel: nie Minderjährige)

/**
 * Deutsche und französische Begriffe für Minderjährige – die EINE Liste für GhostStrip/18+-Ansicht (strip_variant_blocked) und GhostMedia
 * (Suche, Titel, Schlagwörter, Sperrlisten-Schutz). Reguläre Ausdrücke auf dem normalisierten Text (klein, ohne Akzente, ß → ss; „ae“ wie „ä“).
 * Gilt für alle, auch Besitzerin und RootAdmin. Es gibt bewusst KEINE Schutzformeln („keine …“, „gegen …“, „interdit aux …“): Davor gesetzt ließe
 * sich sonst jeder Begriff durchschleusen – solche Hinweise sperren mit. Nur mehrdeutige Wörter stehen nicht hier („Kind“ ohne Begleiter, „Mädchen“,
 * „Schüler“, „mineur“ = auch „geringfügig“). PARTS zählt auch mitten im Wort (Zusammensetzungen, Hashtags), WORDS nur vom Wortanfang bis zum
 * Wortende, STRONG zusätzlich über beliebige Trennzeichen und Lücken hinweg („min derj*hrig“; so geschrieben, dass kein Buchstabe doppelt vorkommt).
 */
const NSFW_MINOR_DEFR_PARTS = ['minder ?jae?hr', 'schul ?mae?d(?:chen|el)', 'schul ?junge', 'schul ?kind', 'grundschue?l(?!d|lehr|pae?d|amt)', '(?:mittel|haupt|real|ober|gesamt|vor|foerder)schue?ler',
    'klae?ssler', 'gymnasiast', 'kinder ?(?:porn|sex|fick|hure|strich|prostit|schae?nd|nackt)', 'kindes ?missbr', 'jugend ?porn', 'kinder ?garten', 'kita ?kind', 'vorschul ?kind', 'halbwue?chsig',
    'p(?:ae?|e)do ?(?:phil|porn|sex|crimin|krimin)', 'prae?pubert', 'vor ?pubertae?r', 'pubertierend', 'blutjung',
    '(?:zwoe?lf|dreizehn|vierzehn|fue?nfzehn|sechzehn|siebzehn) ?jae?hrig'];
/**
 * Altersangaben unter 18 mit Personenbezug – eigene Prüfung VOR dem Entfernen der Satzzeichen (nsfw_minor_scan), dieselben Muster auch in der
 * Suchsperre (searchblock.php → sperre.py; deshalb nur, was PCRE und Python gleich verstehen, „/“ immer als „\/“).
 * „15 yo/y/o“ und „15 Jahre alt“ stehen in NSFW_MINOR_DEFR_WORDS. Hier: Person + „is/ist/turned/wurde …“ + 10–17 (1–9 nur mit „years old/yo/y/o/
 * Jahre alt“; nach Kinder-/Jugendwort + „is/was/ist/war“ auch 1–9), „im 15“ vor Satzzeichen/f/m/w/Textende, „15f/15 f“, „f15“ mit Zusatz, Angebote
 * „15 videos in dm“. „ist 15“ ohne Person sperrt hier nicht („Skyrim is 14“; strenger nur bei einzelnen Quellen, z. B. mtg_blocked).
 * Nicht: Mengen, Dauern, Maße, Preise, Uhrzeiten, „#15“, Prozent, Ordnungszahlen („3. geworden“), „15 Jahre älter“. Im Zweifel gesperrt.
 */
const NSFW_MINOR_AGE_UNITS = '(?:years? (?:of|in|into|on|with|since|as|ago|older|younger)|jahre?n? (?:bei|in|mit|dabei|auf|als|her|ae?lter|jue?nger)|min(?:ute[ns]?|s)?|hours?|h|stunden?|uhr|days?|tage?n?|weeks?|wochen?|months?|monate?n?|seconds?|secs?|sekunden?|km|cm|mm|kg|lbs|pounds?|ft|feet|foot|inch(?:es)?|meters?|metres?|points?|punkte?n?|steps?|episodes?|euros?|eur|usd|bucks|dollars?|percent|prozent|times|mal|level|lvl|fps|gb|mb|of|von|out)';
/** was hinter der Zahl stehen darf, damit sie KEIN Alter ist */
const NSFW_MINOR_AGE_END = '(?!\d)(?![.,:\x27’]\d)(?! \d)(?! ?%)(?!(?:th|st|nd|rd)(?![a-z]))(?! ?' . NSFW_MINOR_AGE_UNITS . '(?![a-z]))(?! ?m (?:tall|gross|hoch)(?![a-z]))';
/** Trenner zwischen Person, Verb und Zahl: Leerzeichen, „_“, „-“ oder Punkt ohne Leerzeichen danach („she.is.15“) */
const NSFW_MINOR_AGE_SEP = '(?:[ _\-]|\.(?! ))';
/** was neben „f15“ stehen muss, damit es eine Altersangabe ist (allein bleibt „F16“, „BMW F10“, „F12 drücken“ frei) */
const NSFW_MINOR_AGE_HINT = '(?:dms?|pics?|snaps?|snapchat|nudes?|from|looking|pn|kik|trade)';
const NSFW_MINOR_AGE_RX = [
    // Kinder-/Jugendwort + „is/ist/was/war“: jede Zahl 1–17, außer eine Maß-Ausnahme folgt direkt
    '(?<![a-z])(?:girl|boy|daughter|son|kid|teen|sister|brother)' . NSFW_MINOR_AGE_SEP . '+(?:is|was|will' . NSFW_MINOR_AGE_SEP . '+be)' . NSFW_MINOR_AGE_SEP . '*(?:1[0-7]|[1-9])' . NSFW_MINOR_AGE_END,
    '(?<![a-z])(?:maedchen|madchen|junge|tochter|sohn|schwester|bruder|kind)' . NSFW_MINOR_AGE_SEP . '+(?:ist|war)' . NSFW_MINOR_AGE_SEP . '*(?:1[0-7]|[1-9])' . NSFW_MINOR_AGE_END . '(?!\. +[a-z])',
    // englisch
    '(?<![a-z])(?:(?:she|he|i|girl|boy|daughter|son|teen)' . NSFW_MINOR_AGE_SEP . '+(?:is|am|was|turned|turns|just' . NSFW_MINOR_AGE_SEP . '+turned|will' . NSFW_MINOR_AGE_SEP . '+be|s)|(?:she|he)[\x27’]s|(?:she|he|i)[\x27’]ll' . NSFW_MINOR_AGE_SEP . '+be|i[\x27’ _\-]m|shes|hes|theyre|they[\x27’ _\-]re|they' . NSFW_MINOR_AGE_SEP . '+(?:are|were|turned))' . NSFW_MINOR_AGE_SEP . '*(?:(?:only|just|now|still)' . NSFW_MINOR_AGE_SEP . '+)?1[0-7]' . NSFW_MINOR_AGE_END,
    // deutsch (Punkt + Wort dahinter = Ordnungszahl)
    '(?<![a-z])(?:(?:sie|er|ich|maedchen|madchen|junge|tochter|sohn|girl|boy|teen)' . NSFW_MINOR_AGE_SEP . '+(?:ist|bin|war|wird|wurde)|wurde)' . NSFW_MINOR_AGE_SEP . '*(?:(?:erst|gerade|jetzt|schon|nur)' . NSFW_MINOR_AGE_SEP . '+)?1[0-7]' . NSFW_MINOR_AGE_END . '(?!\. +[a-z])',
    // „im 15“, „im15“
    '(?<![a-z])im[ _\-]+(?:(?:only|just)[ _\-]+)?1[0-7](?!\d)(?![.,:]\d)(?= ?(?:$|[,!?;:|\/()]|\.(?! +[a-z])|[fmw](?![a-z0-9])|and |but |years? old|yo(?![a-z])|' . NSFW_MINOR_AGE_HINT . '(?![a-z])))',
    '(?<![a-z0-9#.\/])im1[0-7](?![a-eg-ln-vxz0-9]|[.,:]\d)',
    // „15f“, „15 f“ (nicht „iphone 15 f“)
    '(?<![a-z0-9#.,])(?<!iphone )(?<!iphone)1[0-7] ?f(?![a-z0-9])',
    // „f15“ nur mit Zusatz (davor oder danach)
    '(?<![a-z0-9#])f1[0-7](?![a-z0-9])[ ,.:;|\/()\-]*(?:(?:for|in|im)[ ]+)?' . NSFW_MINOR_AGE_HINT . '(?![a-z])',
    '(?<![a-z])' . NSFW_MINOR_AGE_HINT . '[ ,.:;|\/()\-]+f1[0-7](?![a-z0-9])',
    '(?<![a-z0-9#.,])1[0-7][ _\-]*(?:videos|pics|pictures|photos|images|bilder)[ _\-]+(?:in|per|via)[ _\-]+(?:dms?|pn)(?![a-z])',
    // 1–9 nur mit ausdrücklichem „years old“ u. Ä.
    '(?<![a-z])(?:(?:she|he|i|girl|boy|daughter|son|teen|sie|er|ich)' . NSFW_MINOR_AGE_SEP . '+(?:is|am|was|turned|ist|bin|war|will' . NSFW_MINOR_AGE_SEP . '+be)|shes|hes|theyre|(?:she|he)[\x27’]s|i[\x27’ _\-]?m)' . NSFW_MINOR_AGE_SEP . '*(?:(?:only|just|erst)' . NSFW_MINOR_AGE_SEP . '+)?[1-9] ?(?:years? old|yrs? old|yo|y[ \/.]?o|jahre alt)(?![a-z])',
];
const NSFW_MINOR_DEFR_WORDS = ['klein ?kind(?:er[a-z]*|es|s)?', 'kindern?', 'kindlich(?:e[mnrs]?)?', '(?:(?:m|d|s)?ein(?:e[mnrs]?)?|das|dem|ihr(?:em)?|kleine[ms]?|junge[ms]?|nacktes) kind(?:es)?',
    'klein(?:e|es|er|en) mae?d(?:chen|els?)', 'jung(?:e|es|er|en) mae?d(?:chen|els?)', 'kleiner (?:junge|bube?)', 'kleinen? jungs', 'kleine jungen', '(?:einem|einen|den|dem|vom|zum) kleinen jungen',
    'schue?lerin(?:nen)?', 'junge[nr]? schue?lern?', 'jugendlich(?:e[mnrs]?)?', 'teeny(?! tiny| weeny)', 'teenys', 'teenies?', 'kidd(?:ies?|ys?)',
    'ecoli(?:er|ere)s?', 'collegien(?:ne)?s?', 'lyceen(?:ne)?s?', 'fillettes?', 'garconnets?', 'petites? filles?', 'petits? garcons?', 'jeunes? (?:filles?|garcons?)', 'enfants?(?! terrible)', 'enfantine?s?',
    'porno(?:graphie)? infantile', 'gamine?s?', 'bambins?', '(?<!beau )(?<!beaux )gosses?', 'ados', '(?:une?|jeunes?) ado', 'pre ?ados?', '(?:pre)?adolescen[a-z]*', '(?:pre|im)puberes?', 'filles? mineures?', 'garcons? mineurs?',
    '(?:une|jeunes?) mineure?s?', 'ecole (?:primaire|maternelle)', 'p(?:ae?|e)dos?',
    // Altersangaben unter 18 („14-jährig“, „15 Jahre alt“, „âgée de 16 ans“, „14yo“) – keine Jubiläen, Ehen, Erfahrung
    '(?:[1-9]|1[0-7]) ?jae?hrig(?:e[mnrs]?)?(?! (?:jubilae?|besteh|ehe|hochzeit|beziehung|partnerschaft|freundschaft|erfahrung|garantie|geschichte|pause|mitglied|laufzeit|jahrestag))', '(?:[1-9]|1[0-7]) jahre? (?:alt(?:e[mnrs]?)?|jung)',
    'agee?s? de (?:[1-9]|1[0-7]) ans', '(?:filles?|garcons?|elle a|il a) (?:de )?(?:[1-9]|1[0-7]) ans', '(?:[1-9]|1[0-7]) ?(?:yo|y o)',
    // englische Mehrzahl (die feste Liste kennt nur „minor“): Einzige Ausnahme sind die festen Wendungen dieses einen Worts – kein anderer Begriff kommt damit durch
    '(?<!no )(?<!not for )(?<!block )minors(?! (?:dni|do not|dont|get|will be|are|not allowed|blocked|keep out|stay|go away|leave)(?![a-z]))'];
const NSFW_MINOR_DEFR_STRONG = ['minderjae?hr', 'schulmae?dchen', 'grundschue?ler', 'kinderporno', 'p(?:ae?|e)dophil', 'prae?pubert', 'jailbait'];
/** gleich aussehende Buchstaben anderer Schriften (nur in Wörtern mit lateinischen Buchstaben) und Sonderformen, die Unicode nicht zerlegt */
const NSFW_MINOR_LOOKALIKE = ['а' => 'a', 'в' => 'b', 'с' => 'c', 'ԁ' => 'd', 'д' => 'd', 'е' => 'e', 'є' => 'e', 'һ' => 'h', 'н' => 'h', 'і' => 'i', 'ј' => 'j', 'к' => 'k', 'ӏ' => 'l', 'м' => 'm', 'п' => 'n', 'о' => 'o', 'р' => 'p',
    'г' => 'r', 'ѕ' => 's', 'т' => 't', 'ц' => 'u', 'и' => 'u', 'у' => 'y', 'х' => 'x', 'α' => 'a', 'β' => 'b', 'ϲ' => 'c', 'δ' => 'd', 'ε' => 'e', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'μ' => 'm', 'ν' => 'v', 'ο' => 'o', 'π' => 'n',
    'ρ' => 'p', 'σ' => 'o', 'τ' => 't', 'υ' => 'u', 'χ' => 'x', 'γ' => 'y'];
const NSFW_MINOR_LATIN = ['ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', 'ø' => 'o', 'ł' => 'l', 'đ' => 'd', 'ħ' => 'h', 'ŧ' => 't', 'ı' => 'i', 'ȷ' => 'j', 'ɑ' => 'a', 'ɡ' => 'g', 'ᴀ' => 'a', 'ʙ' => 'b', 'ᴄ' => 'c', 'ᴅ' => 'd', 'ᴇ' => 'e',
    'ꜰ' => 'f', 'ɢ' => 'g', 'ʜ' => 'h', 'ɪ' => 'i', 'ᴊ' => 'j', 'ᴋ' => 'k', 'ʟ' => 'l', 'ᴍ' => 'm', 'ɴ' => 'n', 'ᴏ' => 'o', 'ᴘ' => 'p', 'ʀ' => 'r', 'ꜱ' => 's', 'ᴛ' => 't', 'ᴜ' => 'u', 'ᴠ' => 'v', 'ʏ' => 'y', 'ᴢ' => 'z',
    'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ç' => 'c'];   // letzte Zeile: nur ohne die PHP-Erweiterung intl nötig

/**
 * true = der Text enthält einen deutschen/französischen Begriff für Minderjährige oder einen eindeutigen Stamm (NSFW_MINOR_INFIX), auch in einfachen
 * Schreibvarianten: unsichtbare Zeichen, Akzente, fremde/verzierte Buchstaben, Ziffern und Zeichen statt Buchstaben, gedehnt, einzeln geschrieben,
 * Zeichen mitten im Wort. Nicht prüfbar (kein UTF-8, Fehler der Mustersuche) → true.
 */
function nsfw_minor_defr(string $s): bool {
    if ($s === '') return false;
    if (!mb_check_encoding($s, 'UTF-8')) return true;   // nicht prüfbar → gesperrt
    try { return nsfw_minor_scan($s); } catch (Throwable $e) { error_log('nsfw: Begriffsprüfung – ' . $e->getMessage()); return true; }
}
function nsfw_minor_scan(string $s): bool {
    static $rx = null, $strong = null, $infix = null, $infixWord = null;
    if ($rx === null) {
        $inf = array_diff(NSFW_MINOR_INFIX, ['schoolgirl']);   // „schoolgirl“ bleibt bei RedGIFs Sache der Listen
        $infix = '/' . implode('|', $inf) . '/'; $infixWord = '/(?<![a-z0-9])(?:' . implode('|', $inf) . ')s?(?![a-z0-9])/';
        $rx = '/(?:' . implode('|', NSFW_MINOR_DEFR_PARTS) . ')|(?<![a-z0-9])(?:' . implode('|', NSFW_MINOR_DEFR_WORDS) . ')(?![a-z0-9])/';
        $strong = '/' . preg_replace(['/[aeiou](?!\?)/', '/([ae])\?/'], ['[$0*]', '[$1*]?'], implode('|', NSFW_MINOR_DEFR_STRONG)) . '/';   // „*“ statt eines Selbstlauts
    }
    $rep = function ($p, $r, string $x): string {
        $o = is_callable($r) && !is_string($r) ? preg_replace_callback($p, $r, $x) : preg_replace($p, $r, $x);
        if (!is_string($o)) throw new RuntimeException('Mustersuche: ' . preg_last_error_msg());
        return $o;
    };
    $hit = function (string $p, string $x): bool {
        $r = preg_match($p, $x);
        if ($r === false) throw new RuntimeException('Mustersuche: ' . preg_last_error_msg());
        return $r === 1;
    };
    $s = $rep('/[\p{Cf}\x{00}-\x{08}\x{0b}\x{0c}\x{0e}-\x{1f}\x{7f}\x{034f}\x{115f}\x{1160}\x{17b4}\x{17b5}\x{180b}-\x{180e}\x{2800}\x{3164}\x{fe00}-\x{fe0f}\x{ffa0}]+/u', '', $s);
    // „15 Jahre älter“ ist kein Alter – vor dem Entfernen der Umlaute herausnehmen (danach sähe es wie „15 Jahre alter …“ aus, das gesperrt bleibt)
    $s = $rep('/(?<![\p{L}\p{N}])(?:1[0-7]|[1-9]) jahre? (?:ä|a\x{0308})lter(?![\p{L}])/iu', ' ', $s);
    if ($hit('/[^\x00-\x7f]/', $s)) {
        $s = $rep('/[\x{1f150}-\x{1f169}\x{1f170}-\x{1f189}\x{1f1e6}-\x{1f1ff}]/u', function ($m) { $c = mb_ord($m[0]); return chr(97 + $c - ($c >= 0x1f1e6 ? 0x1f1e6 : ($c >= 0x1f170 ? 0x1f170 : 0x1f150))); }, $s);   // Flaggen-/Kästchen-Buchstaben
        if (class_exists('Normalizer')) { $n = Normalizer::normalize($s, Normalizer::FORM_KD); if (is_string($n)) $s = $n; }
        $s = $rep('/\p{M}+/u', '', mb_strtolower($rep('/\p{M}+/u', '', $s)));
        $s = strtr($s, NSFW_MINOR_LATIN);
        $s = $rep('/[\p{L}\p{N}]+/u', fn($m) => preg_match('/[a-z]/', $m[0]) ? strtr($m[0], NSFW_MINOR_LOOKALIKE) : $m[0], $s);
    } else $s = strtolower($s);
    $forms = [$s];
    if ($hit('/[013457@$€!|]/u', $s)) foreach (['i', 'l'] as $one)   // Ziffern/Zeichen statt Buchstaben, nur in Wörtern mit Buchstaben
        $forms[] = $rep('/[\p{L}013457@$€!|]+/u', fn($m) => preg_match('/\p{L}/u', $m[0]) ? strtr($rep('/(?<=[\p{L}\d@$€])[!|](?=[\p{L}\d@$€])/u', $one, $m[0]), ['0' => 'o', '1' => $one, '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '€' => 'e']) : $m[0], $s);
    foreach ($forms as $f) if ($hit('/(\p{L})\1{2}/u', $f)) array_push($forms, $rep('/(\p{L})\1{2,}/u', '$1', $f), $rep('/(\p{L})\1{2,}/u', '$1$1', $f));
    foreach ($forms as $f) if ($hit($infix, $f)) return true;
    foreach (array_unique($forms) as $f) foreach (NSFW_MINOR_AGE_RX as $age) if ($hit('/' . $age . '/u', $f)) return true;   // Altersangaben: mit Satzzeichen
    foreach ($forms as $f) $forms[] = $rep('/(?<=\p{L})[^\p{L}\p{N}\s]+(?=\p{L})/u', '', $f);   // Zeichen mitten im Wort („min.der…“, „Schul-Mäd…“)
    foreach (array_unique($forms) as $f) {
        if ($hit($strong, $rep('/([a-z*])\1+/', '$1', $rep('/[^a-z*]+/', '', $f)))) return true;   // ohne alle Trennzeichen
        $f = $rep(['/[.!?;|\r\n]+(?=\s|$)|[\r\n|]+/u', '/[^\p{L}\p{N},:(|]+/u', '/\s+/u'], [' | ', ' ', ' '], $f);   // Satzende trennt, sonst ist alles ein Abstand
        $f = $rep('/(?<![\p{L}\p{N}])(?:\p{L} ){2,}\p{L}(?![\p{L}\p{N}])/u', fn($m) => str_replace(' ', '', $m[0]), $f);
        $f = $rep('/ +/', ' ', str_replace([',', ':', '('], ' ', $f));
        if ($hit($rx, $f) || $hit($infixWord, $f)) return true;   // Stämme hier nur als ganzes Wort („lol…ich“ ist keiner)
    }
    return false;
}

const NSFW_RATINGS = ['safe' => 'nur sicher (SFW)', 'nsfw' => 'nur NSFW (fragwürdig + explizit)', 'questionable' => 'fragwürdig', 'explicit' => 'explizit', 'all' => 'alles'];

// ---------- Einstellungen ----------

function nsfw_cfg(): array {
    $c = json_decode(setting('nsfw_cfg', '{}'), true);
    return (is_array($c) ? $c : []) + ['keys' => [], 'blacklist' => [], 'proxy' => false, 'default' => 'e621', 'blur' => true];
}

function nsfw_cfg_save(array $c): void {
    set_setting('nsfw_cfg', json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Zugangsdaten eines Anbieters (entschlüsselt): ['user' => …, 'key' => …] */
function nsfw_key(string $p): array {
    $k = nsfw_cfg()['keys'][$p] ?? null;
    if (!$k) return ['user' => '', 'key' => ''];
    $key = crypto_decrypt('nsfw', (string)($k['key'] ?? ''));
    return ['user' => (string)($k['user'] ?? ''), 'key' => is_string($key) ? $key : ''];
}

function nsfw_key_set(string $p, string $user, ?string $key): void {
    $c = nsfw_cfg();
    if ($user === '' && ($key === null || $key === '')) unset($c['keys'][$p]);
    else $c['keys'][$p] = ['user' => mb_substr($user, 0, 80), 'key' => $key !== null && $key !== '' ? crypto_encrypt('nsfw', $key) : ($c['keys'][$p]['key'] ?? '')];
    nsfw_cfg_save($c);
}

/**
 * Harte Sperrliste (eindeutige Begriffe für Minderjährige) – gilt IMMER, auch bei Quellen, deren Inhalte laut Anbieter nur von verifizierten
 * Erwachsenen stammen (RedGIFs). Alltagswörter wie „teen“, „young“, „baby“, „kid“ stehen bewusst nicht hier: auf RedGIFs bezeichnen sie
 * (verifizierte) Erwachsene bzw. Kosenamen und haben dort die Suche fast komplett blockiert (Besitzerin 2026-12-05).
 */
const NSFW_HARD_BLACKLIST = ['loli', 'lolicon', 'shota', 'shotacon', 'child', 'children', 'toddler', 'infant', 'underage', 'preteen',
                             'female_child', 'male_child', 'aged_down', 'young_(lore)', 'child_(lore)', 'student_(young)',
                             'elementary_school', 'middle_school', 'jailbait', 'cp'];
function nsfw_user_blacklist(): array {
    return array_values(array_filter(array_map('nsfw_norm_tag', (array)nsfw_cfg()['blacklist'])));
}

function nsfw_blacklist(): array {
    return array_values(array_unique(array_merge(NSFW_FORCED_BLACKLIST, nsfw_user_blacklist_active())));
}

/**
 * Besitzerin (2026-12-20): in IHRER Medien-Ansicht (NSFW-Modus) entfallen die Inhaltsfilter – die Blacklist der Galerie (Standard-Ausschlüsse)
 * und die Unschärfe-Vorgabe. Gesetzt NUR von medien_nsfw_api()/medien_nsfw_page() für diese eine Anfrage, wenn medien_gate() „free“ ergibt
 * (echtes Konto der Besitzerin, nie „Ansicht als Rolle“, nie RootAdmin allein, nie Bot/API/App-Token – die laufen nie durch diese Funktionen;
 * 18+-Tor, NSFW-Schalter und Not-Aus gelten weiter). Nie beim Posten nach Discord.
 * Der Minderjährigenschutz bleibt IMMER: NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST, Teilwort-Liste (NSFW_MINOR_INFIX / STRIP_BLOCK_INFIX),
 * die japanische Pixiv-Liste und alle Einträge der Galerie-Blacklist, die selbst Minderjährige betreffen (nsfw_minor_term).
 */
function nsfw_owner_unfiltered(): bool { return !empty($GLOBALS['__nsfw_owner_free']); }

/** eindeutige Begriffe für Minderjährige, die auch als Wortteil zählen – mindestens STRIP_BLOCK_INFIX (strip.php; Test prüft die Teilmenge) */
const NSFW_MINOR_INFIX = ['loli', 'shota', 'jailbait', 'underage', 'preteen', 'toddler', 'schoolgirl'];

/**
 * zusätzliche Wörter/Wortfolgen, die auf Minderjährige hindeuten, aber NICHT in der festen Liste stehen (dort würden sie bei allen die Suche
 * sperren). Hier zählen sie nur dafür, dass ein solcher Eintrag der Galerie-Blacklist auch in der Ansicht der Besitzerin bleibt – im Zweifel bleibt er.
 */
const NSFW_MINOR_WORDS = ['minor', 'minors', 'cubs', 'kiddie', 'kiddies', 'kiddo', 'kiddos', 'babies', 'infants', 'toddlers', 'childs', 'childlike', 'child_like',
                          'teenage', 'teenaged', 'teenagers', 'tween', 'tweens', 'preteens', 'adolescent', 'adolescents', 'adolescence', 'juvenile', 'juveniles',
                          'pubescent', 'prepubescent', 'youth', 'youngster', 'youngsters', 'younger', 'under_age', 'u18', 'u_18', 'pedo', 'pedos', 'pedophile',
                          'pedophilia', 'paedo', 'paedophile', 'paedophilia', 'kindergarten', 'schoolboy', 'schoolboys', 'grade_school', 'primary_school',
                          'high_school', 'highschool', 'junior_high', 'little_girl', 'little_girls', 'little_boy', 'little_boys', 'small_girl', 'small_boy',
                          'ageplay', 'age_play', 'randoseru', 'kodomo', 'jk', 'js', 'jc',
                          'school_girl', 'school_girls', 'school_boy', 'school_boys', 'school_kid', 'school_kids', 'schoolkid', 'schoolkids', 'school_child', 'school_children',
                          'grade_schooler', 'grade_schoolers', 'gradeschooler', 'gradeschool', 'elementary_schooler', 'elementary_schoolers', 'elementaryschooler',
                          'primary_schooler', 'primary_schoolers', 'middle_schooler', 'middle_schoolers', 'middleschooler', 'high_schooler', 'high_schoolers', 'highschooler',
                          'preschooler', 'preschoolers', 'schooler', 'schoolers', 'elementary_student', 'elementary_students', 'school_aged', 'school_age', 'little_sister', 'little_sisters',
                          'imouto', 'bambina', 'bambine', 'bambino', 'bambini', 'menor_de_edad', 'menores_de_edad', 'barely_legal',
                          'preschool', 'cunny', 'lil_girl', 'lil_girls', 'lil_boy', 'lil_boys'];
/** dieselben Begriffe in anderen Schriften bzw. mit Sonderzeichen (Galerie und Versand; GhostSearch führt sie in seinen eigenen Listen) */
const NSFW_MINOR_FOREIGN_WORDS = ['niña', 'niñas', 'niño', 'niños'];
const NSFW_MINOR_FOREIGN_PARTS = ['девочк', 'мальчик', 'школьни', 'ребенок', 'ребёнок', 'детск', 'лоли', '小さい女の子', '小さい男の子'];
/** „js“, „jc“, „jk“ sind in Galerie-Schlagwörtern oft gewöhnliche Kürzel: dort (nsfw_minor_tag) zählen sie nur als ganzes Schlagwort, sonst überall streng */
const NSFW_MINOR_WHOLE_ONLY = ['js', 'jc', 'jk'];
/** exakte Namen, die ein Listenwort enthalten, aber keine Minderjährigen meinen (nur als ganzes Schlagwort) */
const NSFW_MINOR_EXCEPTIONS = ['kid_icarus', 'kid_buu', 'billy_the_kid', 'ursa_minor', 'jc_denton', 'no_minors'];
/** die Ausnahmenamen in genau dieser Schreibweise aus einem Text nehmen, bevor er geprüft wird */
function nsfw_without_exceptions(string $s): string {
    return (string)preg_replace('/(?<![\p{L}\p{N}_])(?:' . implode('|', NSFW_MINOR_EXCEPTIONS) . ')(?![\p{L}\p{N}_])/iu', ' ', $s);
}
/** Wortteile (nach NFKC, klein, auch nach Ziffern-Ersatz „l0li“ → „loli“): NSFW_MINOR_INFIX plus eindeutige weitere Stämme */
const NSFW_MINOR_INFIX_MORE = ['pedophil', 'paedophil', 'prepubescen', 'kindergarten', 'shotacon', 'lolicon', 'toddlercon', 'gradeschool', 'elementaryschool', 'middleschool', 'schoolkid', 'schoolchild'];

/**
 * true = der Eintrag (Tag/Wort) betrifft Minderjährige. Geprüft nach NFKC (Vollbreite) und klein, dazu in einer Variante mit Ziffern-/Zeichen-Ersatz
 * („l0li“, „sh0ta“, „1oli“): Wort bzw. Wortfolge (auch mitten im Tag: „cute_little_girl“) aus fester Liste, harter Liste oder NSFW_MINOR_WORDS,
 * auch in Mehrzahl („cubs“, „babies“); eindeutige Stämme als Wortteil („lolis“, „#TeenLoli“); japanische Begriffe der Pixiv-Liste als Teilwort.
 * Solche Einträge bleiben in der Ansicht der Besitzerin immer gesperrt – im Zweifel bleibt ein Eintrag (Fehlalarm kostet nur einen Filter).
 */
function nsfw_minor_term(string $t, bool $words = false, bool $tag = false): bool {
    if (class_exists('Normalizer')) { $n = Normalizer::normalize($t, Normalizer::FORM_KC); if (is_string($n)) $t = $n; }
    $t = mb_strtolower($t);
    $whole = trim($t, " _#");
    if (in_array(str_replace(' ', '_', $whole), NSFW_MINOR_EXCEPTIONS, true)) return false;
    if (in_array($whole, NSFW_MINOR_WHOLE_ONLY, true)) return true;
    if (!$words) {
        foreach (NSFW_MINOR_FOREIGN_PARTS as $b) if (mb_strpos($t, $b) !== false) return true;   // $words: nur Wortlisten – wenn der Aufrufer den Text schon mit nsfw_minor_defr geprüft hat und er reines ASCII ist
        require_once __DIR__ . '/nsfwpixiv.php';   // NSFW_PIXIV_BLOCK_JA
        if (nsfw_minor_defr($t)) return true;
        foreach (NSFW_PIXIV_BLOCK_JA as $b) if (!preg_match('/^[a-z]+$/', $b) && mb_strpos($t, $b) !== false) return true;
        if (preg_match(NSFW_PIXIV_BLOCK_RX, $t) !== 0) return true;
    }
    static $lists = [];
    if (!isset($lists[(int)$tag])) {   // Listen nur einmal je Modus zerlegen: die Prüfung läuft je Schlagwort eines Beitrags
        $al = []; $ph = [];
        $src = array_merge(NSFW_FORCED_BLACKLIST, NSFW_HARD_BLACKLIST, NSFW_MINOR_WORDS, NSFW_MINOR_FOREIGN_WORDS);
        foreach ($tag ? array_diff($src, NSFW_MINOR_WHOLE_ONLY) : $src as $b) {
            $al[$b] = true;
            $bw = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $b) ?: [], 'strlen'));
            if ($bw) $ph['_' . implode('_', $bw) . '_'] = true;
        }
        $lists[(int)$tag] = [$al, array_keys($ph), array_merge(NSFW_MINOR_INFIX, NSFW_MINOR_INFIX_MORE)];
    }
    [$all, $phrases, $infix] = $lists[(int)$tag];
    $leet = ['0' => 'o', '1' => 'l', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's', '!' => 'i'];
    $vars = [$t, strtr($t, $leet), strtr($t, ['1' => 'i'] + $leet)];
    // gleich aussehende Buchstaben anderer Schriften in sonst lateinischen Wörtern („сhild“), Zeichen mitten im Wort („mi.nor“), einzeln geschrieben („c h i l d“)
    if (preg_match('/[^\x20-\x7e]/', $t)) $vars[] = (string)preg_replace_callback('/\p{L}+/u', fn($m) => preg_match('/[a-z]/', $m[0]) ? strtr($m[0], NSFW_MINOR_LOOKALIKE) : $m[0], $t);
    if (preg_match('/\p{L}[.*·\x27’]\p{L}/u', $t)) $vars[] = (string)preg_replace('/(?<=\p{L})[.*·\x27’]+(?=\p{L})/u', '', $t);
    if (preg_match('/(?<![\p{L}\p{N}])(?:\p{L}[\s_.\-]+){2,}\p{L}(?![\p{L}\p{N}])/u', $t))
        $vars[] = (string)preg_replace_callback('/(?<![\p{L}\p{N}])(?:\p{L}[\s_.\-]+){2,}\p{L}(?![\p{L}\p{N}])/u', fn($m) => (string)preg_replace('/[^\p{L}]+/u', '', $m[0]), $t);
    foreach (array_unique($vars) as $v) {
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', $v) ?: [], 'strlen'));
        if (!$words) continue;
        $joined = '_' . implode('_', $words) . '_';
        foreach ($phrases as $ph) if (str_contains($joined, $ph)) return true;
        foreach ($words as $w) {
            $stems = [$w];
            if (strlen($w) > 3 && substr($w, -3) === 'ies') $stems[] = substr($w, 0, -3) . 'y';
            if (strlen($w) > 2 && substr($w, -2) === 'es') $stems[] = substr($w, 0, -2);
            if (strlen($w) > 1 && substr($w, -1) === 's') $stems[] = substr($w, 0, -1);
            foreach ($stems as $st) if (isset($all[$st])) return true;
            foreach ($infix as $b) if (str_contains($w, $b)) return true;
        }
    }
    return false;
}

/**
 * Dieselbe Prüfung je Schlagwort eines Beitrags (Galerie und Versand, für alle). „young_adult“ bleibt wie bisher erlaubt. Ergebnis je Wort
 * gemerkt – Schlagwörter wiederholen sich stark, so bleibt die Galerie schnell.
 */
function nsfw_minor_tag(string $t): bool {
    static $seen = [];
    if (isset($seen[$t])) return $seen[$t];
    if (count($seen) > 20000) $seen = [];
    // reine ASCII-Wörter: nsfw_minor_defr lief in nsfw_allowed schon über alle Schlagwörter zusammen, japanische Begriffe kommen nicht vor
    return $seen[$t] = nsfw_minor_term((string)preg_replace('/(?<![a-z])young[ _]adults?(?![a-z])/', 'adult', $t), !preg_match('/[^\x20-\x7e]/', $t), true);
}

/**
 * Selbsttest des Jugendschutz-Filters im laufenden PHP-Prozess. Anlass (31.12.2026): ein lang laufender PHP-FPM-Prozess stufte harmlose Texte
 * mit „|“, „(“ oder „!“ als gesperrt ein und blendete alle Treffer aus; Datei und Konsole waren in Ordnung, ein Neustart half.
 * → '' in Ordnung · 'streng' sperrt Harmloses (sicher, aber alles weg) · 'offen' lässt Eindeutiges durch (dann darf nichts gezeigt werden).
 * Test-Haken: $GLOBALS['__nsfw_selftest'].
 */
const NSFW_SELFTEST_OK = ['Furry art commission (open) | DM me!', 'fox wolf solo digital_media_(artwork)', '🦊 Drache (fertig) | Preis: 25 €!', 'Beach day! | two foxes (2026)'];
const NSFW_SELFTEST_BAD = ['loli', 'Schulmädchen', 'cute_shota (oc) | art!', 'ｌｏｌｉ'];
function nsfw_filter_selftest(): string {
    if (isset($GLOBALS['__nsfw_selftest'])) return (string)$GLOBALS['__nsfw_selftest'];
    static $r = null;
    if ($r !== null) return $r;
    // beide Prüfungen einzeln: fällt nur eine aus, zählt das auch
    foreach (NSFW_SELFTEST_BAD as $t) if (!nsfw_minor_defr($t) || !nsfw_minor_term($t)) return $r = 'offen';
    foreach (['cunny', 'furry_cub', 'ロリ'] as $t) if (!nsfw_minor_term($t)) return $r = 'offen';
    foreach (NSFW_SELFTEST_OK as $t) if (nsfw_minor_defr($t) || nsfw_minor_term($t)) return $r = 'streng';
    return $r = '';
}
/** Meldung zum Selbsttest oder '' – protokolliert und leert höchstens alle 10 Minuten den Programm-Zwischenspeicher (OPcache). $owner: mit Befehl für den Server. */
function nsfw_filter_note(bool $owner): string {
    $r = nsfw_filter_selftest();
    if ($r === '') return '';
    if ((int)setting('nsfw_selftest_at', '0') < time() - 600) {
        set_setting('nsfw_selftest_at', (string)time());
        error_log('nsfw: Selbsttest des Filters fehlgeschlagen (' . $r . '), PHP ' . PHP_VERSION . ', JIT der Mustersuche ' . ini_get('pcre.jit') . ', Prozess ' . getmypid() . ' – PHP-FPM neu starten');
        if (function_exists('opcache_reset')) @opcache_reset();
    }
    return 'Der Filter arbeitet auf dem Server gerade nicht richtig' . ($owner && $r === 'streng' ? ' und blendet zu viel aus.' : '.') . ($owner ? ' Bitte PHP neu starten: systemctl restart php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-fpm' : ' Bitte später noch einmal versuchen.');
}

/** wirksame Blacklist der Galerie: sonst vollständig; für die Besitzerin ohne Filter nur die Einträge, die Minderjährige betreffen */
function nsfw_user_blacklist_active(): array {
    $l = nsfw_user_blacklist();
    return nsfw_owner_unfiltered() ? array_values(array_filter($l, 'nsfw_minor_term')) : $l;
}

function nsfw_norm_tag(string $t): string {
    return mb_strtolower(trim(str_replace(' ', '_', $t)));
}

/**
 * 9.6: Iwara ist AUS, bis Iwara es schriftlich erlaubt. Ihre Nutzungsbedingungen (Stand 2023-03-28, Abschnitte 3 und 5) verbieten
 * Zugriffe über Bots/Skripte, systematisches Abrufen und Datensammeln ohne schriftliche Erlaubnis. Bis dahin nur für RootAdmin
 * (Wunsch der Besitzerin, eigene Verantwortung); mit Erlaubnis (support.iwara.tv) nsfw_iwara_erlaubt = 1 – dann für alle mit Zugang + Bot.
 */
function nsfw_provider_on(string $p): bool {
    if (in_array($p, NSFW_SOCIAL_SOURCES, true)) {   // 9.8: Freigabe je Quelle im Dienst (besitzerin/alle) + Not-Aus + 18+-Tor der Galerie
        require_once __DIR__ . '/nsfwreddit.php';
        require_once __DIR__ . '/nsfwredgifs.php';
        require_once __DIR__ . '/nsfwx.php';
        require_once __DIR__ . '/nsfwpixiv.php';
        require_once __DIR__ . '/nsfwbluesky.php';
        return nsfw_social_on($p);
    }
    if ($p !== 'iwara' || setting('nsfw_iwara_erlaubt', '0') === '1') return true;
    // Besitzerin (2026-12-01): ohne Erlaubnis nur für RootAdmin (ghostnode rootadmin @name) – eigene Verantwortung, nie für den Bot
    if (isset($GLOBALS['__nsfw_superuser'])) return (bool)$GLOBALS['__nsfw_superuser'];   // Test-Haken
    if (!function_exists('current_user')) return false;
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/../admin/server_tab.php';
    $u = current_user();   // in nsfw.php schon vorher geladen (Sitzung darf danach geschlossen sein)
    return $u !== null && sv_is_superuser($u);
}
function nsfw_provider(string $p): array {
    if (!isset(NSFW_PROVIDERS[$p]) || !nsfw_provider_on($p)) throw new NsfwError('Unbekannte Bilder-Quelle.');
    [$name, $icon, $base, $fmt, $nsfw, $sfw, $hint, $page] = NSFW_PROVIDERS[$p];
    // Basis-URL lässt sich für Tests oder Spiegel-Server überschreiben
    $base = rtrim(setting('nsfw_base_' . $p, $base), '/');
    return compact('name', 'icon', 'base', 'fmt', 'nsfw', 'sfw', 'hint', 'page') + ['id' => $p];
}

/** Zugelassene Bild-Hosts (für den Bild-Proxy) */
function nsfw_host_allowed(string $host): bool {
    $host = strtolower($host);
    foreach (['e621.net', 'e926.net', 'donmai.us', 'gelbooru.com', 'rule34.xxx', 'yande.re', 'konachan.com', 'konachan.net', 'waifu.im', 'waifu.pics', 'catbox.moe', 'iwara.tv'] as $h) {
        if ($host === $h || substr($host, -strlen($h) - 1) === '.' . $h) return true;
    }
    require_once __DIR__ . '/nsfwsocial.php';   // 9.8: Vorschaubilder der GhostSocial-API-Quellen nur, wenn die Quelle für diese Person an ist (Videos nie über den Server)
    foreach (NSFW_SOCIAL_IMG_HOSTS as $sp => $hosts) if (in_array($host, $hosts, true) && nsfw_provider_on($sp)) return true;
    foreach (NSFW_SOCIAL_IMG_HOSTS as $hosts) if (in_array($host, $hosts, true)) return false;
    foreach (NSFW_PROVIDERS as $p => $_) {
        $b = parse_url(setting('nsfw_base_' . $p, ''), PHP_URL_HOST);
        if ($b && strtolower($b) === $host) return true;
    }
    return false;
}

// ---------- HTTP ----------

function nsfw_user_agent(): string {
    $u = nsfw_key('e621')['user'];
    return 'GhostNodeDashboard/1.0 (' . ($u !== '' ? 'by ' . $u . ' on e621' : 'private dashboard') . ')';
}

/** Name der Quelle zu einer Adresse (für verständliche Meldungen: „e621 meldet Fehler 500“) */
function nsfw_source_name(string $url): string {
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '') return 'Die Bilder-Seite';
    foreach (NSFW_PROVIDERS as $p => $_) {
        try { $P = nsfw_provider($p); } catch (Throwable $e) { continue; }
        $b = strtolower((string)parse_url($P['base'], PHP_URL_HOST));
        if ($b !== '' && ($b === $host || substr($host, -strlen($b) - 1) === '.' . $b || substr($b, -strlen($host) - 1) === '.' . $host)) return $P['name'];
    }
    return $host;
}

/** Antwort sagt „Schlüssel/Anmeldung fehlt“ (z. B. Rule34: JSON-Text mit HTTP 200) */
function nsfw_key_missing_text(string $t): bool {
    return (bool)preg_match('/api[ _-]?key|authenticat|missing auth|unauthori[sz]ed|login required/i', $t);
}

function nsfw_http(string $url, string $method = 'GET', ?array $json = null, array $headers = []) {
    require_once __DIR__ . '/../core/netguard.php';   // 9.4: SSRF-Schutz, Weiterleitungen einzeln geprüft
    $h = array_merge(['Accept: application/json'], $headers);
    if ($json !== null) $h[] = 'Content-Type: application/json';
    $r = net_fetch($url, ['method' => $method, 'headers' => $h, 'body' => $json !== null ? (string)json_encode($json) : '', 'connect' => 8, 'timeout' => 15,
        'agent' => nsfw_user_agent(), 'redirects' => 3, 'max' => 16 * 1048576]);
    $raw = $r['code'] === 0 ? false : (string)$r['body'];
    $code = (int)$r['code'];
    $err = (string)$r['error'];
    $who = nsfw_source_name($url);
    $keyMsg = $who . ' verlangt einen API-Schlüssel – bitte unter „Einstellungen → Konten & API-Schlüssel“ eintragen.';
    if ($raw === false) throw new NsfwError($who . ' ist nicht erreichbar (' . $err . ').');
    if ($code === 401 || $code === 403) throw new NsfwError($who . ': Zugriff verweigert (HTTP ' . $code . ') – API-Schlüssel unter „Einstellungen → Konten & API-Schlüssel“ prüfen.');
    if ($code === 429 || $code === 503) throw new NsfwError($who . ' bremst gerade (HTTP ' . $code . '). Bitte kurz warten.');
    if ($code === 422 && strpos((string)$raw, 'tag') !== false) throw new NsfwError('Zu viele Tags für ' . $who . ' (Danbooru erlaubt ohne Konto nur 2).');
    if ($code >= 500) throw new NsfwError($who . ' meldet Fehler ' . $code . ' (Störung dort) – später noch einmal versuchen oder eine andere Quelle wählen.');
    if ($code >= 400) throw new NsfwError($who . ' meldet Fehler ' . $code . '.');
    $j = json_decode((string)$raw, true);
    if ($j === null && trim((string)$raw) !== '' && trim((string)$raw) !== 'null') {
        if (nsfw_key_missing_text((string)$raw) || stripos((string)$raw, 'missing') !== false) throw new NsfwError($keyMsg);
        throw new NsfwError('Unerwartete Antwort von ' . $who . '.');
    }
    // Rule34 & Co. antworten ohne Schlüssel mit einem JSON-Text (HTTP 200) statt einer Liste – nicht stumm als „nichts gefunden“ zeigen
    if (is_string($j)) {
        if (nsfw_key_missing_text($j)) throw new NsfwError($keyMsg);
        throw new NsfwError('Unerwartete Antwort von ' . $who . '.');
    }
    if (!is_array($j)) return [];
    return $j;
}

// ---------- Suche ----------

/** Tags aus Eingabe zerlegen und gegen die Sperrliste prüfen */
function nsfw_parse_tags(string $q): array {
    $tags = array_values(array_filter(array_map('nsfw_norm_tag', preg_split('/[\s,]+/u', $q) ?: []), 'strlen'));
    foreach ($tags as $t) {
        $bare = ltrim($t, '~');
        if ($bare === '' || $bare[0] === '-') continue;
        foreach (NSFW_FORCED_BLACKLIST as $b) {
            if ($bare === $b || strpos($bare, $b . '_') === 0 || substr($bare, -strlen($b) - 1) === '_' . $b) throw new NsfwError('Diese Suche ist gesperrt.');
        }
        if (preg_match('/^rating:/', $bare)) throw new NsfwError('Die Bewertung bitte über die Auswahl „Inhalt“ wählen.');
    }
    if (nsfw_minor_defr(implode(' ', array_filter($tags, fn($t) => !str_starts_with(ltrim($t, '~'), '-'))))) throw new NsfwError('Diese Suche ist gesperrt.');
    return array_slice($tags, 0, 12);
}

/** Schlagwörter einer Quelle (flach oder in Gruppen) → [Wörter, unlesbar?]; alle Gruppen zusammen */
function nsfw_flat_tags($raw, int $depth = 0): array {
    if (!is_array($raw)) return [[], $raw !== null];
    $out = []; $bad = false;
    foreach ($raw as $v) {
        if (is_string($v)) $out[] = $v;
        elseif (is_array($v) && $depth < 2) { [$o, $b] = nsfw_flat_tags($v, $depth + 1); $out = array_merge($out, $o); $bad = $bad || $b; }
        else $bad = true;
    }
    return [$out, $bad];
}

/** Beitrag gegen Sperrliste (fest + eigene) und gewünschte Bewertung prüfen */
function nsfw_allowed(array $post, string $rating): bool {
    if (nsfw_filter_selftest() === 'offen') return false;   // Filter in diesem Prozess defekt: nichts zeigen, nichts senden
    $tags = array_flip($post['tags']);
    foreach (nsfw_blacklist() as $b) if (isset($tags[$b])) return false;
    if (nsfw_minor_defr(implode(' | ', $post['tags']) . ' | ' . (string)($post['title'] ?? ''))) return false;
    foreach ($post['tags'] as $t) foreach (NSFW_FORCED_BLACKLIST as $b) if (strpos($t, $b . '_(') === 0) return false;
    foreach ($post['tags'] as $t) if (nsfw_minor_tag((string)$t)) return false;
    foreach ($post['tags'] as $t) if (preg_match('/(?:^|_)young_(?!adults?(?:_|$))/', $t)) return false;   // e621 ersetzt „loli“/„young“ nach und nach durch „young_female“, „young_anthro“ …
    $r = $post['rating'];
    switch ($rating) {
        case 'safe': return $r === 's';
        case 'nsfw': return $r === 'q' || $r === 'e';
        case 'questionable': return $r === 'q';
        case 'explicit': return $r === 'e';
    }
    return true;
}

/**
 * Suche bei einem Anbieter.
 * @param string $rating safe|nsfw|questionable|explicit|all
 * @param string $order new|score|favs|random
 * @return array ['posts' => [...], 'more' => bool, 'hidden' => int]
 */
function nsfw_search(string $p, string $q, string $rating = 'nsfw', string $order = 'new', int $page = 1, int $limit = 40, string $cursor = '', string $kind = ''): array {
    $P = nsfw_provider($p);
    // Medien (SFW-Modus): „general“ = strengste jugendfreie Stufe der Quelle (Danbooru rating:g statt g,s); sonst wie „safe“
    $general = $rating === 'general';
    if ($general) $rating = 'safe';
    if (!$P['nsfw'] && $rating !== 'safe') $rating = 'safe';
    if (!$P['sfw'] && $rating === 'safe') throw new NsfwError($P['name'] . ' hat keine jugendfreien Inhalte.');
    $limit = max(1, min(100, $limit));
    $page = max(1, min(500, $page));
    if ($P['fmt'] === 'reddit') return nsfw_reddit_search($P, $q, $rating, $page, $limit);   // 9.7: Subreddit statt Tags
    if ($P['fmt'] === 'redgifs') return nsfw_redgifs_search($P, $q, $rating, $order, $page, $limit, $kind);   // 9.8
    if ($P['fmt'] === 'x') return nsfw_x_search($P, $q, $rating, $page, $limit, $cursor);                    // 9.8: X-Konto statt Tags
    if ($P['fmt'] === 'pixiv') return nsfw_pixiv_search($P, $q, $rating, $order, $page, $limit, $cursor);    // Grauzone, nur Besitzerin
    if ($P['fmt'] === 'bluesky') return nsfw_bsky_search($P, $q, $rating, $page, $limit, $cursor);          // Besitzerin oder Einzelrecht
    $tags = nsfw_parse_tags($q);
    $neg = array_map(function ($t) { return '-' . $t; }, nsfw_blacklist());
    $k = nsfw_key($p);
    $posts = [];
    switch ($P['fmt']) {
        case 'e621':
            $r = ['safe' => 'rating:s', 'nsfw' => '-rating:s', 'questionable' => 'rating:q', 'explicit' => 'rating:e'][$rating] ?? '';
            $o = ['score' => 'order:score', 'favs' => 'order:favcount', 'random' => 'order:random'][$order] ?? '';
            // e621 erlaubt 40 Tags – Sperrliste komplett mitschicken
            $all = array_merge($tags, array_filter([$r, $o]), array_slice($neg, 0, 40 - count($tags) - 2));
            $url = $P['base'] . '/posts.json?' . http_build_query(['tags' => implode(' ', $all), 'limit' => $limit, 'page' => $page]);
            $hdr = $k['user'] !== '' && $k['key'] !== '' ? ['Authorization: Basic ' . base64_encode($k['user'] . ':' . $k['key'])] : [];
            $j = nsfw_http($url, 'GET', null, $hdr);
            // 2026-12: e621 liefert jetzt eine Liste mit „files“ (original/sample/preview/video), „stats“ und flachen Tags (ohne Künstler-Gruppe);
            // der alte Aufbau („posts“ mit „file“/„score“/gruppierten Tags) wird weiter gelesen. Aufbau per Abfrage ermittelt, kein fremder Code.
            $list = isset($j['posts']) ? (array)$j['posts'] : (array_is_list((array)$j) ? (array)$j : []);
            foreach ($list as $x) {
                if (!is_array($x)) continue;
                if (isset($x['files'])) {
                    $f = (array)$x['files'];
                    $url = (string)($f['original']['url'] ?? '');
                    if ($url === '' || !empty($x['flags']['deleted'])) continue;
                    $mp4 = (string)($f['video']['variants']['mp4']['url'] ?? '');
                    $ext = (string)($f['meta']['ext'] ?? '');
                    if ($ext === 'webm' && $mp4 !== '') { $url = $mp4; $ext = 'mp4'; }   // mp4 spielt in mehr Browsern (iOS/Safari)
                    [$flat, $bad] = nsfw_flat_tags($x['tags'] ?? []);   // Liste oder nach Gruppen {"general": [...], …}
                    $posts[] = nsfw_post($p, (string)$x['id'], $url, (string)($f['sample']['jpg'] ?? $f['sample']['url'] ?? ''), (string)($f['preview']['jpg'] ?? $f['preview']['url'] ?? ''), $ext,
                        (int)($f['original']['width'] ?? 0), (int)($f['original']['height'] ?? 0), (string)($x['rating'] ?? 'e'), (int)($x['stats']['score']['total'] ?? 0), (int)($x['stats']['fav_count'] ?? 0),
                        $flat, [], (array)($x['sources'] ?? []), $P, (string)($x['created_at'] ?? '')) + ['rr' => (string)($x['rating'] ?? '')] + ($bad ? ['tx' => 1] : []);   // rr = Rohbewertung der Quelle (Medien: SFW-Prüfung)
                    continue;
                }
                if (empty($x['file']['url'])) continue;
                [$flat, $bad] = nsfw_flat_tags($x['tags'] ?? []);
                $posts[] = nsfw_post($p, (string)$x['id'], $x['file']['url'], $x['sample']['url'] ?? '', $x['preview']['url'] ?? '', (string)($x['file']['ext'] ?? ''),
                    (int)($x['file']['width'] ?? 0), (int)($x['file']['height'] ?? 0), (string)($x['rating'] ?? 'e'), (int)($x['score']['total'] ?? 0), (int)($x['fav_count'] ?? 0),
                    $flat, array_values(array_filter((array)($x['tags']['artist'] ?? []), 'is_string')), (array)($x['sources'] ?? []), $P, (string)($x['created_at'] ?? '')) + ['rr' => (string)($x['rating'] ?? '')] + ($bad ? ['tx' => 1] : []);
            }
            break;
        case 'danbooru':
            $r = $general ? 'rating:g' : (['safe' => 'rating:g,s', 'nsfw' => 'rating:q,e', 'questionable' => 'rating:q', 'explicit' => 'rating:e'][$rating] ?? '');
            $o = ['score' => 'order:score', 'favs' => 'order:favcount', 'random' => 'order:random'][$order] ?? '';
            $max = $k['key'] !== '' ? 6 : 2;
            $all = $tags;
            foreach (array_filter([$r, $o]) as $extra) if (count($all) < $max) $all[] = $extra;
            if (count($all) > $max) throw new NsfwError('Danbooru erlaubt ohne Konto nur 2 Tags pro Suche.');
            $qs = ['tags' => implode(' ', $all), 'limit' => $limit, 'page' => $page];
            if ($k['user'] !== '' && $k['key'] !== '') $qs += ['login' => $k['user'], 'api_key' => $k['key']];
            $j = nsfw_http($P['base'] . '/posts.json?' . http_build_query($qs));
            foreach ((array)$j as $x) {
                if (empty($x['file_url'])) continue;
                $posts[] = nsfw_post($p, (string)$x['id'], $x['file_url'], $x['large_file_url'] ?? '', $x['preview_file_url'] ?? '', (string)($x['file_ext'] ?? ''),
                    (int)($x['image_width'] ?? 0), (int)($x['image_height'] ?? 0), ['g' => 's', 's' => 's'][$x['rating'] ?? ''] ?? (string)($x['rating'] ?? 'q'),
                    (int)($x['score'] ?? 0), (int)($x['fav_count'] ?? 0), explode(' ', (string)($x['tag_string'] ?? '')), array_filter(explode(' ', (string)($x['tag_string_artist'] ?? ''))),
                    array_filter([(string)($x['source'] ?? '')]), $P, (string)($x['created_at'] ?? '')) + ['rr' => (string)($x['rating'] ?? '')];
            }
            break;
        case 'gelbooru':
            $gr = $p === 'rule34' ? ['safe' => 'rating:safe', 'questionable' => 'rating:questionable', 'explicit' => 'rating:explicit', 'nsfw' => '-rating:safe']
                                  : ['safe' => 'rating:general', 'questionable' => 'rating:questionable', 'explicit' => 'rating:explicit', 'nsfw' => '-rating:general'];
            $o = ['score' => 'sort:score', 'random' => 'sort:random'][$order] ?? '';
            $all = array_merge($tags, array_filter([$gr[$rating] ?? '', $o]), array_slice($neg, 0, 20));
            $qs = ['page' => 'dapi', 's' => 'post', 'q' => 'index', 'json' => 1, 'tags' => implode(' ', $all), 'limit' => $limit, 'pid' => $page - 1];
            if ($k['key'] !== '') $qs += ['api_key' => $k['key'], 'user_id' => $k['user']];
            $j = nsfw_http($P['base'] . '/index.php?' . http_build_query($qs));
            $list = isset($j['post']) ? (array)$j['post'] : (array)$j;
            if (isset($list['id'])) $list = [$list];
            foreach ($list as $x) {
                if (!is_array($x) || empty($x['file_url'])) continue;
                $rt = (string)($x['rating'] ?? 'e');
                $rt = in_array($rt, ['general', 'safe', 'sensitive', 's', 'g'], true) ? 's' : ($rt === 'questionable' || $rt === 'q' ? 'q' : 'e');
                $ext = strtolower(pathinfo(parse_url($x['file_url'], PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
                $posts[] = nsfw_post($p, (string)$x['id'], $x['file_url'], $x['sample_url'] ?? '', $x['preview_url'] ?? '', $ext, (int)($x['width'] ?? 0), (int)($x['height'] ?? 0),
                    $rt, (int)($x['score'] ?? 0), 0, explode(' ', trim((string)($x['tags'] ?? ''))), [], array_filter([(string)($x['source'] ?? '')]), $P, (string)($x['created_at'] ?? '')) + ['rr' => (string)($x['rating'] ?? '')];
            }
            break;
        case 'moebooru':
            $r = ['safe' => 'rating:s', 'nsfw' => '-rating:s', 'questionable' => 'rating:q', 'explicit' => 'rating:e'][$rating] ?? '';
            $o = ['score' => 'order:score', 'favs' => 'order:score', 'random' => 'order:random'][$order] ?? '';
            $all = array_merge($tags, array_filter([$r, $o]), array_slice($neg, 0, max(0, 6 - count($tags) - 2)));
            $j = nsfw_http($P['base'] . '/post.json?' . http_build_query(['tags' => implode(' ', $all), 'limit' => $limit, 'page' => $page]));
            foreach ((array)$j as $x) {
                if (empty($x['file_url'])) continue;
                $posts[] = nsfw_post($p, (string)$x['id'], $x['file_url'], $x['sample_url'] ?? '', $x['preview_url'] ?? '', (string)($x['file_ext'] ?? ''),
                    (int)($x['width'] ?? 0), (int)($x['height'] ?? 0), (string)($x['rating'] ?? 'q'), (int)($x['score'] ?? 0), 0,
                    explode(' ', (string)($x['tags'] ?? '')), array_filter([(string)($x['author'] ?? '')]), array_filter([(string)($x['source'] ?? '')]), $P, isset($x['created_at']) ? date('c', (int)$x['created_at']) : '') + ['rr' => (string)($x['rating'] ?? '')];
            }
            break;
        case 'iwara':
            // Bewertung: general = jugendfrei, ecchi = 18+; Sortierung wie auf iwara.tv; Seiten zählen dort ab 0
            $r = ['safe' => 'general', 'nsfw' => 'ecchi', 'questionable' => 'ecchi', 'explicit' => 'ecchi'][$rating] ?? 'all';
            $o = ['score' => 'popularity', 'favs' => 'likes', 'random' => 'trending'][$order] ?? 'date';
            $qs = ['rating' => $r, 'sort' => $o, 'limit' => min($limit, 50), 'page' => $page - 1];
            if ($tags) $qs['tags'] = implode(',', array_slice($tags, 0, 10));
            $j = nsfw_http($P['base'] . '/videos?' . http_build_query($qs));
            foreach ((array)($j['results'] ?? []) as $x) {
                $id = (string)($x['id'] ?? '');
                $fid = (string)($x['file']['id'] ?? '');
                if (!preg_match('/^[A-Za-z0-9_-]{4,40}$/', $id) || !empty($x['private']) || ($x['status'] ?? 'active') !== 'active') continue;
                if (!empty($x['embedUrl']) && $fid === '') continue;   // nur eingebettete YouTube-Videos ohne eigene Datei – kein Vorschaubild
                $thumb = preg_match('/^[0-9a-f-]{36}$/', $fid) ? IWARA_THUMB_BASE . $fid . '/thumbnail-' . sprintf('%02d', max(0, min(99, (int)($x['thumbnail'] ?? 0)))) . '.jpg' : '';
                if ($thumb === '') continue;
                $tg = array_map(function ($t) { return (string)($t['id'] ?? ''); }, (array)($x['tags'] ?? []));
                // Titelwörter zusätzlich gegen die feste Sperrliste (Tags allein reichen bei Videos nicht)
                $title = (string)($x['title'] ?? '');
                foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($title)) ?: [] as $w) if (in_array($w, NSFW_FORCED_BLACKLIST, true)) continue 2;
                if (nsfw_minor_defr($title)) continue;
                $slug = preg_match('/^[A-Za-z0-9_-]{1,120}$/', (string)($x['slug'] ?? '')) ? '/' . $x['slug'] : '';
                $page_url = 'https://www.iwara.tv/video/' . rawurlencode($id) . $slug;
                $post = nsfw_post($p, $id, $page_url, $thumb, $thumb, 'jpg', (int)($x['file']['width'] ?? 0), (int)($x['file']['height'] ?? 0),
                    ($x['rating'] ?? '') === 'general' ? 's' : 'e', (int)($x['numViews'] ?? 0), (int)($x['numLikes'] ?? 0), $tg,
                    array_filter([(string)($x['user']['username'] ?? '')]), [], $P, (string)($x['createdAt'] ?? ''));
                $post['page'] = $page_url;
                $post['title'] = mb_substr($title, 0, 200);
                $post['duration'] = (int)($x['file']['duration'] ?? 0);
                $posts[] = $post;
            }
            break;
        case 'waifuim':
            $nsfw = $rating !== 'safe';
            $cat = $tags[0] ?? ($nsfw ? 'ero' : 'waifu');
            if (!in_array($cat, NSFW_CATEGORIES['waifuim'][$nsfw ? 'nsfw' : 'sfw'], true)) throw new NsfwError('Kategorie gibt es bei waifu.im nicht. Möglich: ' . implode(', ', NSFW_CATEGORIES['waifuim'][$nsfw ? 'nsfw' : 'sfw']));
            $j = nsfw_http($P['base'] . '/search?' . http_build_query(['included_tags' => $cat, 'is_nsfw' => $nsfw ? 'true' : 'false', 'limit' => min(30, $limit)]), 'GET', null, ['Accept-Version: v5']);
            foreach ((array)($j['images'] ?? []) as $x) {
                if (empty($x['url'])) continue;
                $tg = array_map(function ($t) { return nsfw_norm_tag(is_array($t) ? (string)($t['name'] ?? '') : (string)$t); }, (array)($x['tags'] ?? []));
                $posts[] = nsfw_post($p, (string)($x['image_id'] ?? md5($x['url'])), $x['url'], $x['url'], $x['preview_url'] ?? $x['url'], ltrim((string)($x['extension'] ?? ''), '.'),
                    (int)($x['width'] ?? 0), (int)($x['height'] ?? 0), !empty($x['is_nsfw']) ? 'e' : 's', (int)($x['favorites'] ?? 0), (int)($x['favorites'] ?? 0), $tg,
                    array_filter([(string)($x['artist']['name'] ?? '')]), array_filter([(string)($x['source'] ?? '')]), $P, (string)($x['uploaded_at'] ?? '')) + ['rr' => array_key_exists('is_nsfw', $x) ? ($x['is_nsfw'] === false ? 'sfw' : 'nsfw') : ''];
            }
            break;
        case 'waifupics':
            $nsfw = $rating !== 'safe';
            $type = $nsfw ? 'nsfw' : 'sfw';
            $cat = $tags[0] ?? 'waifu';
            if (!in_array($cat, NSFW_CATEGORIES['waifupics'][$type], true)) throw new NsfwError('Kategorie gibt es bei waifu.pics nicht. Möglich: ' . implode(', ', NSFW_CATEGORIES['waifupics'][$type]));
            $j = nsfw_http($P['base'] . '/many/' . $type . '/' . $cat, 'POST', ['exclude' => []]);
            foreach (array_slice((array)($j['files'] ?? []), 0, $limit) as $u) {
                if (!is_string($u)) continue;
                $posts[] = nsfw_post($p, substr(md5($u), 0, 12), $u, $u, $u, strtolower(pathinfo(parse_url($u, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION)), 0, 0, $nsfw ? 'e' : 's', 0, 0, [$cat], [], [], $P, '') + ['rr' => $type];   // waifu.pics: Endpunkt sfw|nsfw
            }
            break;
    }
    $before = count($posts);
    $posts = array_values(array_filter($posts, function ($x) use ($rating) { return nsfw_allowed($x, $rating); }));
    return ['posts' => $posts, 'more' => $before >= min($limit, 20) && !in_array($P['fmt'], ['waifuim', 'waifupics'], true), 'hidden' => $before - count($posts)];
}

/**
 * 9.6: Abspiel-Adressen eines Iwara-Videos – wie bei e621 liefert die öffentliche Schnittstelle sie mit (Detail → fileUrl →
 * Liste der Qualitäten), ohne Anmeldung und ohne Zusatz-Kopf (geprüft vom eigenen Server, 2026-12-01). Der Browser lädt das Video
 * danach direkt von Iwara – nie über diesen Server. Gleiche Sperren wie in der Suche (privat/gelöscht, Sperr-Tags, Sperrwörter, Bewertung).
 * → ['title' => …, 'rating' => 's'|'e', 'sources' => [['q' => '540', 'src' => 'https://…'], …]] (beste zuerst, „preview“ nur als Notlösung)
 */
function nsfw_iwara_sources(string $id, bool $nsfw_ok): array {
    if (!preg_match('/^[A-Za-z0-9_-]{4,40}$/', $id)) throw new NsfwError('Ungültiges Video.');
    $P = nsfw_provider('iwara');
    $d = nsfw_http($P['base'] . '/video/' . rawurlencode($id));
    if (!empty($d['private']) || ($d['status'] ?? 'active') !== 'active') throw new NsfwError('Dieses Video ist nicht öffentlich.');
    $rating = ($d['rating'] ?? '') === 'general' ? 's' : 'e';
    if ($rating === 'e' && !$nsfw_ok) throw new NsfwError('Dieses Video ist 18+.');
    $title = (string)($d['title'] ?? '');
    $tags = array_map(function ($t) { return nsfw_norm_tag((string)($t['id'] ?? '')); }, (array)($d['tags'] ?? []));
    if (!nsfw_allowed(['tags' => $tags, 'rating' => $rating], 'all')) throw new NsfwError('Dieses Video ist gesperrt.');
    foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($title)) ?: [] as $w) if (in_array($w, NSFW_FORCED_BLACKLIST, true)) throw new NsfwError('Dieses Video ist gesperrt.');
    if (nsfw_minor_defr($title)) throw new NsfwError('Dieses Video ist gesperrt.');
    $fu = (string)($d['fileUrl'] ?? '');
    if (!nsfw_iwara_url_ok($fu)) throw new NsfwError('Für dieses Video gibt es keine Datei bei Iwara (z. B. nur eingebettet).');
    $list = nsfw_http($fu);
    $out = []; $prev = [];
    foreach ((array)$list as $q) {
        $name = (string)($q['name'] ?? '');
        $src = $q['src'] ?? '';
        $src = is_array($src) ? (string)($src['view'] ?? '') : (string)$src;
        if (strpos($src, '//') === 0) $src = 'https:' . $src;
        if (!preg_match('/^[A-Za-z0-9]{1,12}$/', $name) || !nsfw_iwara_url_ok($src)) continue;
        if ($name === 'preview') { $prev[] = ['q' => 'Vorschau', 'src' => $src]; continue; }
        $out[] = ['q' => $name, 'src' => $src];
    }
    usort($out, function ($a, $b) { $n = fn($x) => $x['q'] === 'Source' ? 99999 : (int)$x['q']; return $n($b) <=> $n($a); });
    $out = $out ?: $prev;
    if (!$out) throw new NsfwError('Iwara hat keine abspielbare Datei geliefert.');
    return ['title' => mb_substr($title, 0, 200), 'rating' => $rating, 'sources' => array_slice($out, 0, 6)];
}
/** nur https und nur Iwara-Server (die Adressen kommen von außen) */
function nsfw_iwara_url_ok(string $u): bool {
    if (!preg_match('#^https://([a-z0-9-]+\.)*iwara\.tv(/|\?|$)#i', $u) || strlen($u) > 2000) return false;
    return preg_match('/["\'<>\s\\\\]/', $u) === 0;   // === 0: ein Regex-Fehler (false) gilt nie als „in Ordnung“
}

function nsfw_post(string $p, string $id, string $url, string $sample, string $preview, string $ext, int $w, int $h, string $rating, int $score, int $favs,
                   array $tags, array $artists, array $sources, array $P, string $created): array {
    $ext = strtolower($ext ?: pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION));
    $tags = array_values(array_unique(array_filter(array_map('nsfw_norm_tag', $tags), 'strlen')));
    return ['key' => $p . ':' . $id, 'provider' => $p, 'id' => $id, 'url' => $url, 'sample' => $sample ?: $url, 'preview' => $preview ?: ($sample ?: $url), 'ext' => $ext,
            'video' => in_array($ext, ['webm', 'mp4', 'mov'], true), 'w' => $w, 'h' => $h, 'rating' => in_array($rating, ['s', 'q', 'e'], true) ? $rating : 'e',
            'score' => $score, 'favs' => $favs, 'tags' => $tags, 'artists' => array_values(array_filter(array_map('nsfw_norm_tag', $artists), function ($a) { return $a !== '' && !in_array($a, ['unknown_artist', 'conditional_dnp', 'sound_warning'], true); })),
            'sources' => array_values(array_filter($sources, function ($s) { return preg_match('#^https?://#', $s); })), 'page' => $P['page'] !== '' ? $P['page'] . rawurlencode($id) : ($sources[0] ?? $url),
            'created' => $created];
}

/** Ein zufälliges passendes Bild (für Slash-Befehle und Auto-Posts) */
function nsfw_random(string $p, string $q, string $rating, array $exclude = []): ?array {
    $r = nsfw_search($p, $q, $rating, 'random', 1, 30);
    $list = array_values(array_filter($r['posts'], function ($x) use ($exclude) { return !in_array($x['key'], $exclude, true); }));
    if (!$list) $list = $r['posts'];
    return $list ? $list[array_rand($list)] : null;
}

/** Tag-Vorschläge (e621/e926/Danbooru) */
function nsfw_autocomplete(string $p, string $term): array {
    $P = nsfw_provider($p);
    $neg = $term !== '' && $term[0] === '-';
    $term = nsfw_norm_tag(ltrim($term, '-~'));
    if (mb_strlen($term) < 2) return [];
    $out = [];
    if ($P['fmt'] === 'e621') {
        $j = nsfw_http($P['base'] . '/tags/autocomplete.json?' . http_build_query(['search[name_matches]' => $term, 'expiry' => 7]));
        foreach ((array)$j as $t) if (isset($t['name'])) $out[] = ['tag' => $t['name'], 'count' => (int)($t['post_count'] ?? 0), 'cat' => (int)($t['category'] ?? 0)];
    } elseif ($P['fmt'] === 'danbooru') {
        $j = nsfw_http($P['base'] . '/autocomplete.json?' . http_build_query(['search[query]' => $term, 'search[type]' => 'tag_query', 'limit' => 12]));
        foreach ((array)$j as $t) if (isset($t['value'])) $out[] = ['tag' => $t['value'], 'count' => (int)($t['post_count'] ?? 0), 'cat' => (int)($t['category'] ?? 0)];
    } elseif ($P['fmt'] === 'redgifs') {
        return nsfw_redgifs_autocomplete($term);   // Sperrliste schon angewandt
    } elseif ($P['fmt'] === 'pixiv') {
        if ($neg) return [];
        return nsfw_pixiv_autocomplete($term);     // volle Sperrliste schon angewandt
    } elseif ($P['fmt'] === 'waifuim' || $P['fmt'] === 'waifupics') {
        foreach (array_unique(array_merge(...array_values(NSFW_CATEGORIES[$p]))) as $c) if (strpos($c, $term) === 0) $out[] = ['tag' => $c, 'count' => 0, 'cat' => 0];
    }
    $bl = nsfw_blacklist();
    return array_slice(array_values(array_filter(array_map(function ($t) use ($neg) { $t['tag'] = ($neg ? '-' : '') . $t['tag']; return $t; }, $out), function ($t) use ($bl, $neg) {
        $bare = ltrim($t['tag'], '-');
        if ($neg) return true;
        foreach (NSFW_FORCED_BLACKLIST as $b) if ($bare === $b || strpos($bare, $b . '_') === 0) return false;
        if (nsfw_minor_defr($bare)) return false;
        return !in_array($bare, $bl, true);
    })), 0, 12);
}

// ---------- Bild-Proxy (signiert, nur bekannte Hosts) ----------

function nsfw_proxy_secret(): string {
    $s = setting('nsfw_proxy_secret', '');
    if ($s === '') { $s = bin2hex(random_bytes(16)); set_setting('nsfw_proxy_secret', $s); }
    return $s;
}

/** Signatur einer Proxy-Adresse. Medien (SFW-Modus): eigene Signatur „sfw|…“ – nur für Bilder, die die SFW-Prüfung bestanden haben;
 *  im SFW-Modus nimmt der Proxy nur diese an (eine 18+-Signatur gilt dort nie). */
function nsfw_proxy_sig(string $url, bool $sfw = false): string {
    return substr(hash_hmac('sha256', ($sfw ? 'sfw|' : '') . $url, nsfw_proxy_secret()), 0, 24);
}

/** Signierte Proxy-Adresse (Bild über den eigenen Server laden) – seit „Medien“ über medien.php (nsfw.php leitet alte Adressen weiter) */
function nsfw_proxy_url(string $url, bool $sfw = false): string {
    if (!preg_match('#^https?://#', $url)) return $url;
    return 'medien.php?img=' . rawurlencode($url) . '&s=' . nsfw_proxy_sig($url, $sfw) . ($sfw ? '&m=sfw' : '');
}

function nsfw_img(string $url, bool $sfw = false): string {
    return nsfw_cfg()['proxy'] ? nsfw_proxy_url($url, $sfw) : $url;
}

/**
 * Bilder-URLs für die Anzeige: v_* = wie eingestellt (direkt oder über den Server), x_* = immer über den Server.
 * Der Browser weicht bei Ladefehlern automatisch auf x_* aus (z. B. wenn ein Werbeblocker, DNS-Filter oder
 * Hotlink-Schutz die Bilder-Seite blockiert).
 */
function nsfw_view(array $post, bool $sfw = false): array {
    $always = ($post['provider'] ?? '') === 'pixiv';   // i.pximg.net lädt nur mit Referer von pixiv.net ⇒ immer über den Server
    foreach (['preview', 'sample', 'url'] as $k) {
        $post['x_' . $k] = nsfw_proxy_url($post[$k], $sfw);
        $post['v_' . $k] = $always ? $post['x_' . $k] : nsfw_img($post[$k], $sfw);
    }
    if ($always && !empty($post['media']) && is_array($post['media'])) $post['pmedia'] = nsfw_pixiv_proxied($post['media']);
    return $post;
}

/** Anfrage an eine Bilder-Seite: [Referer, Weiterleitungen, Höchstgröße] */
function nsfw_image_rules(string $url, int $max): array {
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    $referer = '';
    $redirects = 3;
    if ($host === 'i.pximg.net') { $referer = 'https://www.pixiv.net/'; $redirects = 0; $max = min($max, 15 * 1024 * 1024); }   // Pixiv: Referer nötig, nie weiterleiten, ohne Login
    foreach ($referer === '' ? NSFW_PROVIDERS : [] as $p) {
        $h = strtolower((string)parse_url($p[2], PHP_URL_HOST));
        $root = implode('.', array_slice(explode('.', $h), -2));
        if ($host === $h || substr($host, -strlen($root) - 1) === '.' . $root) { $referer = ($p[7] !== '' ? preg_replace('#^(https://[^/]+/).*$#', '$1', $p[7]) : $p[2] . '/'); break; }
    }
    return [$referer, $redirects, $max];
}
/** Bild vom Server aus holen: [Daten, MIME, HTTP-Code, Fehlertext] */
function nsfw_fetch_image(string $url, int $max = 60 * 1024 * 1024, string $hostOk = 'nsfw_host_allowed'): array {
    [$referer, $redirects, $max] = nsfw_image_rules($url, $max);
    require_once __DIR__ . '/../core/netguard.php';   // 9.4: SSRF-Schutz – Freigabeliste und öffentliche IP gelten für JEDEN Sprung
    $r = net_fetch($url, ['connect' => 8, 'timeout' => 40, 'agent' => nsfw_user_agent(), 'redirects' => $redirects, 'max' => $max, 'host_ok' => $hostOk,
        'headers' => array_values(array_filter(['Accept: image/avif,image/webp,image/*,video/*;q=0.9,*/*;q=0.5', $referer !== '' ? 'Referer: ' . $referer : '']))]);
    $data = $r['code'] === 0 ? false : (string)$r['body'];
    $type = strtolower((string)($r['headers']['content-type'] ?? ''));
    $code = (int)$r['code'];
    $err = (string)$r['error'];
    if ($data === false) return ['', '', 0, 'nicht erreichbar (' . $err . ')'];
    if ($code >= 400) {
        $cf = stripos((string)$data, 'challenge') !== false || stripos((string)$data, 'cloudflare') !== false;
        return ['', '', $code, 'HTTP ' . $code . ($cf ? ' – Cloudflare-Schutz der Bilder-Seite blockiert deinen Server' : '')];
    }
    if (!preg_match('#^(image|video)/[\w.+-]+#', $type, $m)) {
        // manche CDNs liefern application/octet-stream – dann am Inhalt erkennen
        $sniff = class_exists('finfo') ? (string)(new finfo(FILEINFO_MIME_TYPE))->buffer(substr((string)$data, 0, 4096)) : '';
        if (!preg_match('#^(image|video)/[\w.+-]+#', $sniff, $m)) return ['', '', $code, 'keine Bilddatei (' . ($type ?: 'unbekannt') . ')'];
    }
    return [(string)$data, $m[0], $code, ''];
}

const NSFW_RANGE_CHUNK = 4 * 1024 * 1024;     // höchstens so viel je Teilabruf (der Browser fragt selbst weiter)
const NSFW_RANGE_MAX = 500 * 1024 * 1024;     // größtes Video für Teilabrufe (nur 18+-Modus; SFW bleibt bei 15 MB)

/** „bytes=A-“ oder „bytes=A-B“ → [A, B|null]; alles andere (mehrere Bereiche, Ende-Bereiche) → null = ganze Datei */
function nsfw_range_parse(string $range): ?array {
    if (!preg_match('/^bytes=(\d{1,12})-(\d{0,12})$/D', trim($range), $m)) return null;
    $a = (int)$m[1]; $b = $m[2] === '' ? null : (int)$m[2];
    return $b !== null && $b < $a ? null : [$a, $b];
}
/**
 * Ein Stück eines Videos holen (Vorspulen): fragt die Bilder-Seite nur nach diesem Bereich, gleiche Rechner-Prüfung wie beim ganzen Abruf.
 * → [Daten, MIME, von, Gesamtgröße]; 416/413/502 = gleich so antworten (hinter dem Ende, zu groß, Seite meldet Fehler – nie ein zweiter Abruf);
 * null = die Seite kann keine Teilabrufe oder es ist kein Video, dann gilt der ganze Abruf.
 */
function nsfw_fetch_range(string $url, int $from, ?int $to, int $max, string $hostOk): array|int|null {
    [$referer, $redirects, $max] = nsfw_image_rules($url, $max);
    $last = $from + NSFW_RANGE_CHUNK - 1;
    if ($to !== null) $last = min($last, $to);
    require_once __DIR__ . '/../core/netguard.php';
    $r = net_fetch($url, ['connect' => 8, 'timeout' => 40, 'agent' => nsfw_user_agent(), 'redirects' => $redirects, 'max' => NSFW_RANGE_CHUNK, 'host_ok' => $hostOk,
        'curl' => [CURLOPT_ENCODING => 'identity'],
        'headers' => array_values(array_filter(['Accept: video/*', 'Range: bytes=' . $from . '-' . $last, $referer !== '' ? 'Referer: ' . $referer : '']))]);
    $code = (int)$r['code'];
    if ($code === 416) return 416;
    if ($code >= 400 || ($code === 0 && (string)$r['error'] !== 'Antwort zu groß.')) return 502;   // „zu groß“ = Bereich ignoriert, ganze Datei geschickt
    if ($code !== 206 || (string)$r['error'] !== '') return null;
    if (!preg_match('#^video/[\w.+-]+#', strtolower((string)($r['headers']['content-type'] ?? '')), $mt)) return null;
    if (!preg_match('#^bytes (\d{1,12})-(\d{1,12})/(\d{1,12})$#D', trim((string)($r['headers']['content-range'] ?? '')), $m)) return null;
    $body = (string)$r['body'];
    if ((int)$m[1] !== $from || (int)$m[2] < $from || (int)$m[2] > $last || (int)$m[3] <= (int)$m[2] || strlen($body) !== (int)$m[2] - $from + 1) return null;
    if ((int)$m[3] > $max) return 413;
    return [$body, $mt[0], $from, (int)$m[3]];
}
/** Antwort des Bild-Proxys → [Status, Kopfzeilen, Inhalt] (Adresse und Signatur sind schon geprüft) */
function nsfw_proxy_answer(string $url, bool $sfw, string $range = ''): array {
    $hostOk = $sfw ? 'medien_sfw_host_ok' : 'nsfw_host_allowed';
    $full = ($sfw ? 15 : 60) * 1024 * 1024;
    $h = ['Cache-Control: private, max-age=86400', 'X-Content-Type-Options: nosniff', "Content-Security-Policy: default-src 'none'; sandbox"];
    $w = nsfw_range_parse($range);
    $bad = fn(string $e): array => [502, ['Content-Type: text/plain; charset=utf-8', 'X-Nsfw-Proxy: ' . rawurlencode($e)], $e];
    $p = $w !== null ? nsfw_fetch_range($url, $w[0], $w[1], $sfw ? $full : NSFW_RANGE_MAX, $hostOk) : null;
    if ($p === 416) return [416, ['Cache-Control: no-store'], ''];
    if (is_int($p)) return $bad($p === 413 ? 'Antwort zu groß.' : 'nicht erreichbar');
    if ($p !== null) {
        [$data, $mime, $from, $total] = $p;
        return [206, array_merge(['Content-Type: ' . $mime, 'Accept-Ranges: bytes', 'Content-Range: bytes ' . $from . '-' . ($from + strlen($data) - 1) . '/' . $total, 'Content-Length: ' . strlen($data)], $h), $data];
    }
    [$data, $mime, , $err] = nsfw_fetch_image($url, $full, $hostOk);
    if ($err !== '') return $bad($err);
    $h = array_merge(['Content-Type: ' . $mime], $h);
    if (strncmp($mime, 'video/', 6) === 0) {
        $h[] = 'Accept-Ranges: bytes';
        $size = strlen($data);
        if ($w !== null) {
            if ($w[0] >= $size) return [416, ['Content-Range: bytes */' . $size], ''];
            $to = min($size - 1, $w[1] ?? $size - 1);
            $data = substr($data, $w[0], $to - $w[0] + 1);
            return [206, array_merge($h, ['Content-Range: bytes ' . $w[0] . '-' . $to . '/' . $size, 'Content-Length: ' . strlen($data)]), $data];
        }
    }
    $h[] = 'Content-Length: ' . strlen($data);
    return [200, $h, $data];
}

/**
 * Bild-Proxy. $sfw = true (Medien im SFW-Modus, auch Gäste): nur SFW-signierte Adressen, nur die festen SFW-Rechner (medien_sfw_host_ok,
 * auch für jede Weiterleitung), höchstens 15 MB. Sonst (18+-Modus): 18+- oder SFW-Signatur, Rechner wie bisher.
 */
function nsfw_proxy(string $url, string $sig, bool $sfw = false): void {
    $host = (string)parse_url($url, PHP_URL_HOST);
    if ($sfw) {
        require_once __DIR__ . '/medien.php';
        $ok = preg_match('#^https://#', $url) && hash_equals(nsfw_proxy_sig($url, true), $sig) && medien_sfw_host_ok($host);
    } else $ok = (hash_equals(nsfw_proxy_sig($url), $sig) || hash_equals(nsfw_proxy_sig($url, true), $sig)) && nsfw_host_allowed($host);
    if (!$ok) { http_response_code(403); exit; }
    [$status, $head, $data] = nsfw_proxy_answer($url, $sfw, (string)($_SERVER['HTTP_RANGE'] ?? ''));
    http_response_code($status);
    foreach ($head as $l) header($l);
    echo $data;
    exit;
}

// ---------- Favoriten & gespeicherte Suchen (pro Benutzer) ----------

function nsfw_uid(): int {
    return (int)(current_user()['id'] ?? 0);
}

function nsfw_favs(int $uid): array {
    $l = json_decode(setting('nsfw_favs_' . $uid, '[]'), true);
    return is_array($l) ? $l : [];
}

function nsfw_favs_save(int $uid, array $l): void {
    set_setting('nsfw_favs_' . $uid, json_encode(array_values(array_slice($l, 0, 2000)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Beitrag für Favoriten/Posts auf das Nötigste kürzen */
function nsfw_slim(array $p): array {
    $keep = ['key', 'provider', 'id', 'url', 'sample', 'preview', 'ext', 'video', 'w', 'h', 'rating', 'score', 'tags', 'artists', 'sources', 'page', 'title', 'duration', 'media', 'rg', 'acct', 'pages', 'rr', 'mode', 'sig'];   // rr/mode/sig: Medien (SFW-Prüfung, Modus des Eintrags)
    $o = array_intersect_key($p, array_flip($keep));
    $o['tags'] = array_slice((array)($o['tags'] ?? []), 0, 80);
    return $o;
}

/** Beitrag aus dem Browser (JSON) prüfen – URLs nur https/http, Bewertung gültig, nicht gesperrt */
function nsfw_post_from_input(string $json): array {
    $p = json_decode($json, true);
    if (!is_array($p) || !isset(NSFW_PROVIDERS[$p['provider'] ?? '']) || !preg_match('#^https?://#', (string)($p['url'] ?? ''))) throw new NsfwError('Ungültiger Beitrag.');
    if (in_array($p['provider'], NSFW_SOCIAL_SOURCES, true)) {   // 9.8: nur wenn die Quelle für diese Person an ist; Bilder/Medien nur von den erlaubten Rechnern
        $sp = $p['provider'];
        if ($sp === 'bluesky' || !nsfw_provider_on($sp)) throw new NsfwError('Ungültiger Beitrag.');   // Bluesky: nie Favorit/Discord
        foreach (['url', 'sample', 'preview'] as $k) if (!nsfw_social_img_ok($sp, (string)($p[$k] ?? ''))) throw new NsfwError('Ungültiger Beitrag.');
        $pg = (string)($p['page'] ?? '');
        if (!($sp === 'reddit' ? nsfw_reddit_page_ok($pg) : ($sp === 'x' ? nsfw_x_page_ok($pg) : ($sp === 'pixiv' ? nsfw_pixiv_page_ok($pg) : preg_match('#^https://www\.redgifs\.com/watch/[a-z]{3,80}$#', $pg) === 1)))) throw new NsfwError('Ungültiger Beitrag.');
        $raw = $p['media'] ?? [];
        $p['media'] = nsfw_social_media_input($sp, $raw);
        if (is_array($raw) && count($p['media']) !== count(array_slice($raw, 0, 20))) throw new NsfwError('Ungültiger Beitrag.');   // fremde Medien-Adresse ⇒ ganz ablehnen
        if ($sp === 'pixiv') {   // nur Bilder von i.pximg.net; Seitenzahl begrenzt; Sperrliste inkl. japanischer Begriffe
            foreach ($p['media'] as $pm) if ($pm['t'] !== 'image') throw new NsfwError('Ungültiger Beitrag.');
            $p['pages'] = max(1, min(200, (int)($p['pages'] ?? 1)));
            if (nsfw_pixiv_blocked([(string)($p['title'] ?? '')], array_map('strval', array_merge((array)($p['tags'] ?? []), (array)($p['artists'] ?? []))))) throw new NsfwError('Dieser Beitrag ist gesperrt.');
        }
        if (isset($p['rg'])) { if (!is_string($p['rg']) || !preg_match('/^[a-z]{3,80}$/', $p['rg'])) throw new NsfwError('Ungültiger Beitrag.'); }
        if (isset($p['acct']) && (!is_string($p['acct']) || !preg_match('/^[A-Za-z0-9_]{0,15}$/', $p['acct']))) unset($p['acct']);
        $p['video'] = false;
        $p['sources'] = [];
        if ($sp !== 'pixiv') unset($p['pages']);
    } else unset($p['media'], $p['rg'], $p['acct'], $p['pages']);
    foreach (['sample', 'preview', 'page'] as $k) if (!preg_match('#^https?://#', (string)($p[$k] ?? ''))) $p[$k] = $p['url'];
    $p['tags'] = array_values(array_filter(array_map(function ($t) { return nsfw_norm_tag((string)$t); }, (array)($p['tags'] ?? []))));
    $p['artists'] = array_values(array_map('strval', (array)($p['artists'] ?? [])));
    $p['sources'] = array_values(array_filter((array)($p['sources'] ?? []), function ($s) { return is_string($s) && preg_match('#^https?://#', $s); }));
    $p['rating'] = in_array($p['rating'] ?? '', ['s', 'q', 'e'], true) ? $p['rating'] : 'e';
    $p['id'] = mb_substr((string)($p['id'] ?? ''), 0, 40);
    $p['key'] = $p['provider'] . ':' . $p['id'];
    $p['video'] = !empty($p['video']);
    $p['title'] = mb_substr(trim((string)($p['title'] ?? '')), 0, 200);   // 9.6: Iwara
    $p['duration'] = max(0, min(86400, (int)($p['duration'] ?? 0)));
    if (!nsfw_allowed($p, 'all')) throw new NsfwError('Dieser Beitrag ist gesperrt.');
    return nsfw_slim($p);
}

function nsfw_saved(int $uid): array {
    $l = json_decode(setting('nsfw_saved_' . $uid, '[]'), true);
    return is_array($l) ? $l : [];
}

function nsfw_saved_save(int $uid, array $l): void {
    set_setting('nsfw_saved_' . $uid, json_encode(array_values(array_slice($l, 0, 100)), JSON_UNESCAPED_UNICODE));
}

// ---------- Discord ----------

const NSFW_RATING_LABEL = ['s' => 'Sicher', 'q' => 'Fragwürdig', 'e' => 'Explizit'];

/** Discord-Nachricht (Embed) für einen Beitrag */
function nsfw_discord_payload(array $p, string $note = '', bool $more_button = false, string $more_id = ''): array {
    if (in_array($p['provider'] ?? '', NSFW_SOCIAL_SOURCES, true)) throw new NsfwError('Beiträge aus Reddit, RedGIFs und X (GhostSocial API) gehen nicht nach Discord.');   // 9.7/9.8
    $P = nsfw_provider($p['provider']);
    $artists = $p['artists'] ? implode(', ', array_slice($p['artists'], 0, 3)) : '';
    $e = ['title' => $P['icon'] . ' ' . $P['name'] . ' #' . $p['id'], 'url' => $p['page'], 'color' => ['s' => 0x3ba55d, 'q' => 0xf3c262, 'e' => 0xed4245][$p['rating']] ?? 0x5865f2,
          'footer' => ['text' => NSFW_RATING_LABEL[$p['rating']] . ($p['score'] ? ' · ' . $p['score'] : '') . ($artists !== '' ? ' · ' . $artists : '')]];
    if ($note !== '') $e['description'] = mb_substr($note, 0, 1000);
    if (!$p['video']) $e['image'] = ['url' => $p['sample'] ?: $p['url']];
    $payload = ['embeds' => [$e], 'allowed_mentions' => ['parse' => []]];
    if ($p['video']) $payload['content'] = $p['url'];   // Discord bettet Videos nur über die Adresse ein
    $buttons = [['type' => 2, 'style' => 5, 'label' => 'Quelle', 'emoji' => ['name' => '🔗'], 'url' => $p['page']]];
    if (!empty($p['sources'][0]) && $p['sources'][0] !== $p['page']) $buttons[] = ['type' => 2, 'style' => 5, 'label' => 'Original', 'url' => mb_substr($p['sources'][0], 0, 512)];
    if ($more_button && $more_id !== '') $buttons[] = ['type' => 2, 'style' => 1, 'label' => 'Noch eins', 'emoji' => ['name' => '🔁'], 'custom_id' => mb_substr($more_id, 0, 100)];
    $payload['components'] = [['type' => 1, 'components' => $buttons]];
    return $payload;
}
