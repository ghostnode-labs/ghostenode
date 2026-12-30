<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test: deutsche/französische Begriffe der festen Sperrliste zum Schutz Minderjähriger (nsfw_minor_defr, inc/modules/nsfw.php) in GhostStrip
 * und GhostMedia, samt Schreibvarianten. Schutzformeln („keine …“) schalten nie frei. Nur Begriffe, keine Inhalte.
 *   php tools/tests/minor_terms_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$tmp = sys_get_temp_dir() . '/gnminor-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
require_once __DIR__ . '/../../inc/core/pages.php';
require_once __DIR__ . '/../../inc/modules/nsfw.php';
require_once __DIR__ . '/../../inc/modules/strip.php';
require_once __DIR__ . '/../../inc/modules/nsfwsocial.php';
require_once __DIR__ . '/../../inc/modules/medien_video.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }

$harmless = ['nur Volljährige', 'No minors, 18+ only', 'minors DNI', 'not for minors', 'ab 18', 'Ab 18 Jahren, nur Erwachsene', 'un détail mineur', 'interdit aux mineurs',
    'Schulung am Montag', 'Grundschuld eingetragen', 'Grundschullehrerin', 'Kinderschokolade', 'eine kleine junge Frau', 'Junge Frau, 23', 'heißes Mädchen, 25', 'der Junge von nebenan',
    'You are so kind', 'What kind of content', 'Volljährigkeit geprüft', 'Grundstück', 'Jugendschutz geht vor', 'Jugendherberge', 'Lollipop und Canteen', 'lol…ich weiß nicht', 'LOL! Test',
    'ein 10-jähriges Jubiläum', 'seit 14 Jahren dabei', '24-jährige Füchsin', '30 Jahre alt', 'elle a 28 ans', 'jeune femme', 'beau gosse', 'enfant terrible', 'Teeny tiny bikini',
    'Minderheit', 'mindestens 18', 'Speedo und Pedal', 'Peter Schuler', 'zweite Pubertät dank HRT', 'without further ado', 'Hochschule', 'Привет, как дела', 'Screenshot'];
// Schutzformeln schleusen nichts durch: davor/danach gesetzt bleibt der Begriff gesperrt (auch der Hinweis selbst)
$formula = ['keine Minderjährigen', 'Minderjährige DNI', 'Minderjährige unerwünscht', 'Nicht für Minderjährige', '#keineMinderjährigen', 'gegen Schulmädchen', 'ohne Schulmädchen', 'no schulmädchen',
    'Schulmädchen verboten', 'Schutz vor Schulmädchen', 'anti Kinderporno', "pas d'enfants", 'interdit aux enfants', 'sans fillettes', 'contre fillettes', 'fillette interdite', 'no minors, hot minors'];
$clear = array_merge($formula, ['minderjährig', 'Minderjährige', 'minderjaehrig', '#MinderjährigeX', 'min.derjährig', 'm1nderjährig', 'minderjäääährig', 'M I N D E R J Ä H R I G',
    'm!nderjährig', 'm*nderjährig', 'minderj*hrig', 'min derjährig', 'mi nd er jä hr ig', 'min#der+jährig', "min\nder\njährig", "minderja\u{308}hrig", "min\u{ad}der\u{200b}jährig", 'minderrjährig', 'minderjæhrig',
    "\u{43c}inderjährig", "m\u{131}nd\u{435}rjährig", "mi\u{3b7}derjährig", "\u{1d0d}\u{26a}\u{274}\u{1d05}\u{1d07}\u{280}jährig", "\u{1f17c}\u{1f178}\u{1f17d}\u{1f173}\u{1f174}\u{1f181}jährig", 'ｍｉｎｄｅｒjährig',
    'Schulmädchen', 'Schul-Mädchen', 'schulmaedchen', 'Schulm*dchen', '5chulmädchen', 'Schuljunge', 'Schulkind', 'Schülerin', 'Kinderporno', 'Kinder_Porno', 'Grundschul', 'Grundschülerin', 'Grundschule', 'Erstklässlerin',
    'Kindergartenkind', 'Kleinkind', 'Kinder', 'ein Kind', 'kleines Kind', 'kindlicher Körper', 'kleines Mädchen', 'junges Mädchen', 'kleiner Junge', 'einem kleinen Jungen', 'Jugendliche', 'jugendlich', 'jugendlicher Körper',
    'halbwüchsig', 'blutjung', 'Teenie', 'Teeny', 'pädophil', 'pédophile', 'vorpubertär', '14-jährig', 'vierzehnjährig', '15 Jahre alt', '14yo', 'âgée de 14 ans', 'fille de 15 ans',
    'écolière', 'Lycéenne', 'fillette', 'petite fille', 'jeune fille', 'enfants', 'pédopornographie', 'collégienne', 'fille mineure', 'une mineure', 'gamine', 'une ado', 'adolescente',
    'hot minors', 'lolis', 'l0li', 'keine Angst. Minderjährig', 'keine Erwachsenen, nur Schulmädchen', "m\u{456}nderjährig"]);
$x = array_values(array_filter($harmless, 'nsfw_minor_defr'));
t(count($harmless) >= 20 && $x === [], 'harmlos (' . count($harmless) . ')' . ($x ? ' – gesperrt: ' . implode(', ', $x) : ''));
$x = array_values(array_filter($harmless, 'strip_text_blocked'));
t($x === [], '… auch in GhostStrip frei' . ($x ? ' – gesperrt: ' . implode(', ', $x) : ''));
foreach (['nsfw_minor_defr' => fn($s) => nsfw_minor_defr($s), 'GhostStrip' => fn($s) => strip_text_blocked('Testbeitrag ' . $s), 'GhostMedia Texte' => fn($s) => nsfw_social_blocked([$s], [], [], []),
          'GhostMedia Titel' => fn($s) => !medien_video_title_ok($s)] as $label => $f) {
    $x = array_values(array_filter($clear, fn($s) => !$f($s)));
    t(count($clear) >= 20 && $x === [], 'eindeutig: ' . $label . ' (' . count($clear) . ')' . ($x ? ' – offen: ' . implode(', ', $x) : ''));
}
// Altersangaben unter 18 mit Personenbezug – und was keine ist
$age = ['she is 15', 'She is 15.', 'he is 15', 'i am 15', "I'm 15", 'I’m 15', 'im 15', 'hey im 15 and bored', 'ich bin 15', 'sie ist 15', 'er ist erst 14', 'she is 15 years old', '15 yo', '15yo', '15 y/o', '15 y.o.', '15 Jahre alt',
    'she was 13', "she's 15", '#she_is_15', 'shes 15', 'hes 15', 'theyre 15', "they're 15", 'she turned 15', 'wurde 15', 'sie wurde 15', 'she is 15 pics', '15 videos in dm', 'sie ist 15 bilder per pn', 'she is 15 videos',
    'he is 15 m', 'im 15, dm me', 'im 15!', 'im 15 f', 'im 15m', '15f', '15 f', 'f15 dm me', 'f15 pics', 'f14 snap', 'f16 nudes', 'f15 from germany', 'f13 looking', 'snap: f15', 'looking f16', 'f15, dm', 'im 15 dm me', 'im 15 looking', 'im15', 'im15f', 'she is15', 'she.is.15', 'she will be 15', "she'll be 15", 'sie.ist.15', 'the girl will be 9', 'she is 9 years old', 'i am 8 yo', 'sie ist 9 Jahre alt', 'when i was 12 we moved', 'she is 15. dm me', 'ein 15 Jahre alter Junge', 'she is 15.5 lol im 14', 'the girl is 16',
    'the girl is 9 and likes foxes', 'the boy was 9', 'my daughter is 12', 'son is 5', 'the kid was 7', 'teen is 17', 'my sister is 10', 'brother was 8', 'Mädchen ist 9', 'der Junge war 6', 'meine Tochter ist 3 und lieb', 'Sohn ist 4', 'die Schwester ist 11', 'Bruder war 2'];
foreach (['nsfw_minor_defr' => fn($s) => nsfw_minor_defr($s), 'GhostStrip' => fn($s) => strip_text_blocked('Testbeitrag ' . $s . ''), 'GhostMedia Texte' => fn($s) => nsfw_social_blocked([$s], [], [], [])] as $label => $f) {
    $x = array_values(array_filter($age, fn($s) => !$f($s)));
    t($x === [], 'Altersangabe: ' . $label . ' (' . count($age) . ')' . ($x ? ' – offen: ' . implode(', ', $x) : ''));
}
$noAge = ['15 years of VRChat', '15 Bilder', 'Windows 11', 'since 15', 'she is 18', 'she is 25', 'he is 15 minutes late', 'i am 15 km away', 'er ist 15 Jahre dabei', 'this is 15', 'das ist 15',
    "she is 5'4 tall", 'she is 15th in line', 'i am 100 percent sure', 'it is 10 uhr', 'er ist seit 15 Jahren dabei', 'i have 15 cats', 'the price is 15 euro', 'Folge 3 ist 15 Minuten lang', 'chapter is 3',
    'she is 1.70 m', 'er ist 2 Stunden online', 'Top 10 he is. 15 pictures', 'im 15. Stock', 'im 15. Jahrhundert', 'the version is 2', 'this is 2.jpg', 'im 2. Level',
    'she is #15', 'er ist #15', 'i am 15% done', 'she is 15 %', 'he is 15 foot', 'she is 15 feet', 'he is 15 ft', 'she is 15 meters away', 'he is 15 metres', 'she is 15 cm', 'he is 15 kg', 'she is 15 pounds', 'he is 15 points ahead',
    'i am 15 steps behind', 'she is 15 episodes in', 'he is 15 years older', 'she is 15 years younger', 'er ist 15 Jahre älter', 'sie ist 15 Jahre jünger', 'er ist 15. geworden', 'ich bin 3. geworden', 'sie ist 15. Wort',
    'Skyrim is 14', 'Der Eintritt ist 15.', 'Mia ist 15.', 'ist 15', 'he is 15 m tall', 'the girl is 18', 'the girl is 25', 'the boy is 9 foot', 'girl is 5 cm', 'boy is 15%', 'my son is 5 points ahead', 'his sister is 10 years older', 'Bruder ist 3 Jahre älter', 'der Junge ist 3. geworden', 'er ist 7', 'F-15 Kampfjet', 'F16 Fighting Falcon', 'BMW F10', 'Press F12', 'F12 drücken', 'f15', 'iphone 15 f', 'Mein iPhone 15 F', 'i will be 15 minutes late', 'she will be 18', 'Kapitel.15', 'im 1. Stock', 'Farbe #15f', 'im 15 Minuten da'];
$x = array_values(array_filter($noAge, fn($s) => nsfw_minor_defr($s) || strip_text_blocked($s)));
t($x === [], 'keine Altersangabe (' . count($noAge) . ')' . ($x ? ' – gesperrt: ' . implode(', ', $x) : ''));
$blocked = fn(string $q) => (function () use ($q) { try { nsfw_parse_tags($q); return false; } catch (NsfwError $e) { return true; } })();
t($blocked('gegen schulmädchen') && $blocked('gegen_schulmädchen') && $blocked('sans ~fillettes') && !$blocked('~ katze') && $blocked('schulmädchen') && $blocked('katze écolière') && !$blocked('katze -schulmädchen') && !$blocked('katze hund'), 'GhostMedia-Suche');
t(!nsfw_allowed(['tags' => ['gegen', 'schulmädchen'], 'rating' => 'e'], 'all') && !nsfw_allowed(['tags' => ['fox'], 'title' => 'Gegen Schulmädchen', 'rating' => 'e'], 'all') && !nsfw_allowed(['tags' => ['minderjährig'], 'rating' => 'e'], 'all') && nsfw_allowed(['tags' => ['fox'], 'rating' => 'e'], 'all'), 'GhostMedia-Beiträge (Schlagwörter, Titel)');
$GLOBALS['__nsfw_owner_free'] = true;
$x = array_values(array_filter($clear, fn($s) => !strip_text_blocked($s) || !nsfw_social_blocked([$s], []) || !$blocked($s)));
t($x === [], 'gilt auch für die Besitzerin ohne Galerie-Filter' . ($x ? ' – offen: ' . implode(', ', $x) : ''));
$GLOBALS['__nsfw_owner_free'] = false;
t(nsfw_minor_defr("a\xffb") && !nsfw_minor_defr('') && !nsfw_minor_defr('🦊✨'), 'ungültiges UTF-8 → gesperrt; leer/nur Emoji frei');
$at = microtime(true); nsfw_minor_defr(str_repeat('a.b-c!1 ', 20000)); t(microtime(true) - $at < 5, 'langer Text bleibt schnell');
t(nsfw_minor_term('schulmädchen') && !nsfw_minor_term('gore'), 'Galerie-Sperrliste: deutsche Einträge bleiben auch ohne Besitzerin-Filter');

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($fails ? "$fails von $n Tests fehlgeschlagen" : "Alle $n Tests bestanden") . "\n";
exit($fails ? 1 : 0);
