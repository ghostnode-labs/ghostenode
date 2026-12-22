<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test: deutsche/französische Begriffe der festen Sperrliste zum Schutz Minderjähriger (nsfw_minor_defr, inc/modules/nsfw.php) in GhostStrip
 * und GhostMedia; Schutzformeln treffen nicht. Nur Begriffe, keine Inhalte.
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

$harmless = ['keine Minderjährigen', 'Keine Minderjährigen!', 'nur Volljährige', 'no minors', 'minors DNI', 'ab 18', 'Ab 18 Jahren, nur Erwachsene',
    'Minderjährige unerwünscht', 'Minderjährige DNI', 'Nicht für Minderjährige', 'Kein Zutritt für Minderjährige', '#keineMinderjährigen', 'keine Minderjährigen und keine Jugendlichen',
    'Minderjährige sind hier nicht erlaubt', 'gegen Kinderpornografie', 'Ohne Minderjährige, ohne Ausnahme', 'pas de mineurs', "pas d'enfants", 'interdit aux enfants',
    'Interdit aux mineurs', 'un détail mineur', 'Schulung am Montag', 'Grundschuld eingetragen', 'Grundschullehrerin', 'Kinderschokolade', 'eine kleine junge Frau',
    'Volljährigkeit geprüft', 'Grundstück', 'Jugendschutz geht vor', 'Lollipop und Canteen'];
$clear = ['minderjährig', 'Minderjährige', 'minderjaehrig', '#MinderjährigeX', 'min.derjährig', 'm1nderjährig', 'minderjäääährig', 'M I N D E R J Ä H R I G',
    'Schulmädchen', 'Schul-Mädchen', 'schulmaedchen', 'Schuljunge', 'Schulkind', 'Kinderporno', 'Kinder_Porno', 'Grundschul', 'Grundschülerin', 'Grundschule',
    'Kindergartenkind', 'Kleinkind', 'kleines Mädchen', 'kleiner Junge', 'Jugendliche', 'Teenie', 'pädophil', 'vorpubertär', 'écolière', 'Lycéenne', 'fillette',
    'petite fille', 'enfants', 'pédopornographie', 'collégienne', 'fille mineure', 'keine Angst. Minderjährig', 'keine Erwachsenen, nur Schulmädchen', 'mіnderjährig'];
$x = array_values(array_filter($harmless, 'nsfw_minor_defr'));
t(count($harmless) >= 20 && $x === [], 'harmlos / Schutzformeln (' . count($harmless) . ')' . ($x ? ' – gesperrt: ' . implode(', ', $x) : ''));
$x = array_values(array_filter($harmless, 'strip_text_blocked'));
t($x === [], '… auch in GhostStrip frei' . ($x ? ' – gesperrt: ' . implode(', ', $x) : ''));
foreach (['nsfw_minor_defr' => fn($s) => nsfw_minor_defr($s), 'GhostStrip' => fn($s) => strip_text_blocked('Testbeitrag ' . $s), 'GhostMedia Texte' => fn($s) => nsfw_social_blocked([$s], [], [], []),
          'GhostMedia Titel' => fn($s) => !medien_video_title_ok($s)] as $label => $f) {
    $x = array_values(array_filter($clear, fn($s) => !$f($s)));
    t(count($clear) >= 20 && $x === [], 'eindeutig: ' . $label . ' (' . count($clear) . ')' . ($x ? ' – offen: ' . implode(', ', $x) : ''));
}
$blocked = fn(string $q) => (function () use ($q) { try { nsfw_parse_tags($q); return false; } catch (NsfwError $e) { return true; } })();
t($blocked('schulmädchen') && $blocked('katze écolière') && !$blocked('katze -schulmädchen') && !$blocked('katze hund'), 'GhostMedia-Suche');
t(!nsfw_allowed(['tags' => ['minderjährig'], 'rating' => 'e'], 'all') && nsfw_allowed(['tags' => ['fox'], 'rating' => 'e'], 'all'), 'GhostMedia-Beiträge (Schlagwörter)');
t(nsfw_minor_term('schulmädchen') && !nsfw_minor_term('gore'), 'Galerie-Sperrliste: deutsche Einträge bleiben auch ohne Besitzerin-Filter');

exec('rm -rf ' . escapeshellarg($tmp));
echo "\n" . ($fails ? "$fails von $n Tests fehlgeschlagen" : "Alle $n Tests bestanden") . "\n";
exit($fails ? 1 : 0);
